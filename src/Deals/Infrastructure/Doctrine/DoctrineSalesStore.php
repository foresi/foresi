<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Deals\Infrastructure\Doctrine;

use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Query\Expr\Join;
use Foresi\Deals\Application\DealFilter;
use Foresi\Deals\Application\SalesStore;
use Foresi\Deals\Contract\BillingDocumentType;
use Foresi\Deals\Domain\BillingPlanEntry;
use Foresi\Deals\Domain\Deal;
use Foresi\Deals\Domain\DealContact;
use Foresi\Deals\Domain\DealLine;
use Foresi\Deals\Domain\DealLink;
use Foresi\Deals\Domain\DealStatus;
use Foresi\Deals\Domain\LostReason;
use Foresi\Deals\Domain\Stage;
use Foresi\Shared\Domain\Id;

/**
 * The records of Sales in Doctrine. Adding and removing write at once, inside
 * the unit of work around them, so what a use case reads next sees them.
 */
final readonly class DoctrineSalesStore implements SalesStore
{
    public function __construct(private EntityManagerInterface $em)
    {
    }

    public function deal(string $id): ?Deal
    {
        return Id::isValid($id) ? $this->em->find(Deal::class, $id) : null;
    }

    public function deals(DealFilter $filter): array
    {
        $query = $this->em->createQueryBuilder()
            ->select('d')
            ->from(Deal::class, 'd')
            ->where('d.trashedAt IS NULL')
            ->orderBy('d.createdAt', \SortDirection::Descending)
            ->addOrderBy('d.id', \SortDirection::Descending);
        if ($filter->status instanceof DealStatus) {
            $query->andWhere('d.status = :status')->setParameter('status', $filter->status->value);
        }
        foreach (['stageId' => $filter->stageId, 'ownerUserId' => $filter->ownerUserId, 'clientPartyId' => $filter->clientPartyId] as $field => $value) {
            if (null !== $value) {
                $query->andWhere(\sprintf('d.%s = :%s', $field, $field))->setParameter($field, $value);
            }
        }
        if (null !== $filter->text) {
            $query->andWhere("LOWER(d.title) LIKE :text ESCAPE '!'")
                ->setParameter('text', '%'.str_replace(['!', '%', '_'], ['!!', '!%', '!_'], mb_strtolower($filter->text)).'%');
        }
        if (null !== $filter->tagged) {
            [$within, $tag, $ids] = $filter->tagged;
            $query->andWhere('EXISTS (SELECT 1 FROM '.$within.' AND '.$tag.' IN (:tagIds))')
                ->setParameter('tagIds', $ids);
        }
        /** @var list<Deal> $deals */
        $deals = $query->getQuery()->getResult();

        return $deals;
    }

    public function openDealsIn(string $stageId): int
    {
        return (int) $this->em->createQueryBuilder()
            ->select('COUNT(d.id)')
            ->from(Deal::class, 'd')
            ->where('d.stageId = :stage AND d.status = :open AND d.trashedAt IS NULL')
            ->setParameter('stage', $stageId)
            ->setParameter('open', DealStatus::Open->value)
            ->getQuery()
            ->getSingleScalarResult();
    }

    public function linesOf(string $dealId): array
    {
        /** @var list<DealLine> $lines */
        $lines = $this->em->getRepository(DealLine::class)->findBy(['dealId' => $dealId], ['position' => 'ASC', 'id' => 'ASC']);

        return $lines;
    }

    public function linesOfDeals(array $dealIds): array
    {
        if ([] === $dealIds) {
            return [];
        }
        $byDeal = [];
        foreach (array_chunk(array_values(array_unique($dealIds)), 1000) as $chunk) {
            /** @var list<DealLine> $lines */
            $lines = $this->em->createQuery('SELECT l FROM '.DealLine::class.' l WHERE l.dealId IN (:ids) ORDER BY l.position ASC, l.id ASC')
                ->setParameter('ids', $chunk)
                ->getResult();
            foreach ($lines as $line) {
                $byDeal[$line->dealId()][] = $line;
            }
        }

        return $byDeal;
    }

    public function lineOfProject(string $projectId): ?DealLine
    {
        return $this->em->getRepository(DealLine::class)->findOneBy(['projectId' => $projectId]);
    }

    public function linesWithProjects(): array
    {
        /* @var list<DealLine> */
        return $this->em->createQuery('SELECT l FROM '.DealLine::class.' l WHERE l.projectId IS NOT NULL')->getResult();
    }

    public function dealsById(array $ids): array
    {
        $deals = [];
        foreach (array_chunk(array_values(array_unique($ids)), 1000) as $chunk) {
            /** @var list<Deal> $found */
            $found = $this->em->createQuery('SELECT d FROM '.Deal::class.' d WHERE d.id IN (:ids)')->setParameter('ids', $chunk)->getResult();
            foreach ($found as $deal) {
                $deals[$deal->id()] = $deal;
            }
        }

        return $deals;
    }

    public function contactsOf(string $dealId): array
    {
        /** @var list<DealContact> $contacts */
        $contacts = $this->em->getRepository(DealContact::class)->findBy(['dealId' => $dealId], ['position' => 'ASC']);

        return $contacts;
    }

    public function linksOf(string $dealId): array
    {
        /** @var list<DealLink> $links */
        $links = $this->em->createQueryBuilder()
            ->select('l')
            ->from(DealLink::class, 'l')
            ->where('l.fromDealId = :deal OR l.toDealId = :deal')
            ->setParameter('deal', $dealId)
            ->orderBy('l.id', \SortDirection::Ascending)
            ->getQuery()
            ->getResult();

        return $links;
    }

    public function stage(string $id): ?Stage
    {
        return Id::isValid($id) ? $this->em->find(Stage::class, $id) : null;
    }

    public function stageByKey(string $key): ?Stage
    {
        return $this->em->getRepository(Stage::class)->findOneBy(['key' => $key]);
    }

    public function stages(bool $includeArchived = false): array
    {
        /** @var list<Stage> $stages */
        $stages = $this->ordered(Stage::class, $includeArchived);

        return $stages;
    }

    public function lostReason(string $id): ?LostReason
    {
        return Id::isValid($id) ? $this->em->find(LostReason::class, $id) : null;
    }

    public function lostReasonByKey(string $key): ?LostReason
    {
        return $this->em->getRepository(LostReason::class)->findOneBy(['key' => $key]);
    }

    public function lostReasons(bool $includeArchived = false): array
    {
        /** @var list<LostReason> $reasons */
        $reasons = $this->ordered(LostReason::class, $includeArchived);

        return $reasons;
    }

    public function billingPlanOf(string $dealId): array
    {
        /** @var list<BillingPlanEntry> $entries */
        $entries = $this->em->createQueryBuilder()
            ->select('e')
            ->from(BillingPlanEntry::class, 'e')
            ->where('e.dealId = :deal')
            ->setParameter('deal', $dealId)
            ->orderBy('e.createdAt', \SortDirection::Ascending)
            ->addOrderBy('e.id', \SortDirection::Ascending)
            ->getQuery()
            ->getResult();

        return $entries;
    }

    public function billingEntry(string $id): ?BillingPlanEntry
    {
        return $this->em->find(BillingPlanEntry::class, $id);
    }

    public function billingEntryOfLine(string $lineId): ?BillingPlanEntry
    {
        return $this->em->getRepository(BillingPlanEntry::class)->findOneBy(['lineId' => $lineId]);
    }

    public function billingEntriesFulfilledBy(BillingDocumentType $type, string $documentId): array
    {
        /** @var list<BillingPlanEntry> $entries */
        $entries = $this->em->createQueryBuilder()
            ->select('e')
            ->from(BillingPlanEntry::class, 'e')
            ->where('e.fulfilledType = :type')
            ->andWhere('e.fulfilledId = :id')
            ->setParameter('type', $type->value)
            ->setParameter('id', $documentId)
            ->orderBy('e.id', \SortDirection::Ascending)
            ->getQuery()
            ->getResult();

        return $entries;
    }

    public function openBillingEntries(): array
    {
        /** @var list<BillingPlanEntry> $entries */
        $entries = $this->em->createQueryBuilder()
            ->select('e')
            ->from(BillingPlanEntry::class, 'e')
            ->join(Deal::class, 'd', Join::ON, 'd.id = e.dealId')
            ->where('e.fulfilledId IS NULL')
            ->andWhere('d.status = :won')
            ->andWhere('d.trashedAt IS NULL')
            ->setParameter('won', DealStatus::Won->value)
            ->orderBy('e.createdAt', \SortDirection::Ascending)
            ->addOrderBy('e.id', \SortDirection::Ascending)
            ->getQuery()
            ->getResult();

        return $entries;
    }

    public function add(Deal|DealLine|DealContact|DealLink|Stage|LostReason|BillingPlanEntry $record): void
    {
        $this->em->persist($record);
        $this->em->flush();
    }

    public function remove(DealLine|DealContact|DealLink|BillingPlanEntry $record): void
    {
        $this->em->remove($record);
        $this->em->flush();
    }

    /**
     * @param class-string<Stage|LostReason> $class
     *
     * @return list<object>
     */
    private function ordered(string $class, bool $includeArchived): array
    {
        $query = $this->em->createQueryBuilder()
            ->select('r')
            ->addSelect('CASE WHEN r.archivedAt IS NULL THEN 0 ELSE 1 END AS HIDDEN archivedLast')
            ->from($class, 'r')
            ->orderBy('archivedLast', \SortDirection::Ascending)
            ->addOrderBy('r.position', \SortDirection::Ascending)
            ->addOrderBy('r.id', \SortDirection::Ascending);
        if (!$includeArchived) {
            $query->where('r.archivedAt IS NULL');
        }
        /** @var list<object> $records */
        $records = $query->getQuery()->getResult();

        return $records;
    }
}
