<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\CashFlow\Infrastructure\Doctrine;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\EntityManagerInterface;
use Foresi\CashFlow\Application\CashFlowStore;
use Foresi\CashFlow\Contract\PairingState;
use Foresi\CashFlow\Domain\Checkpoint;
use Foresi\CashFlow\Domain\DocumentPairing;
use Foresi\CashFlow\Domain\ExpectedDate;
use Foresi\CashFlow\Domain\ForecastSetting;
use Foresi\CashFlow\Domain\MinimumBalance;
use Foresi\CashFlow\Domain\PlannedItem;
use Foresi\CashFlow\Domain\Scenario;
use Foresi\Party\Domain\FirmBankAccount;
use Foresi\Shared\Domain\Id;
use Symfony\Contracts\Service\ResetInterface;

/**
 * The records of the cash flow in Doctrine. A write is flushed by the unit of work around it.
 * The planned items and the scenarios are read once a request: a forecast, its lists and the
 * definitions of every list ask for them several times (ADR 0055). Adding one, removing one or
 * clearing the entity manager reads them again.
 */
final class DoctrineCashFlowStore implements CashFlowStore, ResetInterface
{
    /** @var list<PlannedItem>|null */
    private ?array $plannedItems = null;

    /** @var list<Scenario>|null */
    private ?array $scenarios = null;

    /** The forecast settings, read once a request: false before they are read. */
    private ForecastSetting|false|null $forecastSetting = false;

    public function __construct(private readonly EntityManagerInterface $entityManager)
    {
    }

    public function reset(): void
    {
        $this->plannedItems = null;
        $this->scenarios = null;
        $this->forecastSetting = false;
    }

    public function plannedItem(string $id): ?PlannedItem
    {
        return Id::isValid($id) ? $this->entityManager->find(PlannedItem::class, $id) : null;
    }

    public function plannedItems(): array
    {
        if (!$this->stillManaged($this->plannedItems)) {
            /** @var list<PlannedItem> $items */
            $items = $this->entityManager->createQueryBuilder()
                ->select('i')->from(PlannedItem::class, 'i')
                ->orderBy('i.createdAt')->addOrderBy('i.id')
                ->getQuery()->getResult();
            $this->plannedItems = $items;
        }

        return $this->plannedItems;
    }

    public function add(PlannedItem|Checkpoint|ExpectedDate|MinimumBalance|ForecastSetting|DocumentPairing|Scenario $record): void
    {
        $this->entityManager->persist($record);
        $this->forget($record);
    }

    public function remove(PlannedItem|ExpectedDate|MinimumBalance|DocumentPairing|Scenario $record): void
    {
        $this->entityManager->remove($record);
    }

    public function scenario(string $id): ?Scenario
    {
        return Id::isValid($id) ? $this->entityManager->find(Scenario::class, $id) : null;
    }

    public function scenarios(): array
    {
        if (!$this->stillManaged($this->scenarios)) {
            /** @var list<Scenario> $scenarios */
            $scenarios = $this->entityManager->createQueryBuilder()
                ->select('s')->from(Scenario::class, 's')
                ->getQuery()->getResult();
            $this->scenarios = $scenarios;
        }
        // A scenario moved in this request is sorted by its new position.
        $scenarios = $this->scenarios;
        usort($scenarios, static fn (Scenario $a, Scenario $b): int => [$a->position(), $a->createdAt(), $a->id()] <=> [$b->position(), $b->createdAt(), $b->id()]);

        return $scenarios;
    }

    public function checkpoint(FirmBankAccount $account, \DateTimeImmutable $on): ?Checkpoint
    {
        return $this->entityManager->getRepository(Checkpoint::class)->findOneBy(['account' => $account, 'on' => $on]);
    }

    public function latestCheckpoint(FirmBankAccount $account, \DateTimeImmutable $on): ?Checkpoint
    {
        $checkpoint = $this->entityManager->createQueryBuilder()
            ->select('c')->from(Checkpoint::class, 'c')
            ->where('c.account = :account')->andWhere('c.on <= :on')
            ->setParameter('account', $account)->setParameter('on', $on, Types::DATE_IMMUTABLE)
            ->orderBy('c.on', \SortDirection::Descending)->setMaxResults(1)
            ->getQuery()->getOneOrNullResult();

        return $checkpoint instanceof Checkpoint ? $checkpoint : null;
    }

    public function expectedDate(string $subjectType, string $subjectId): ?ExpectedDate
    {
        return $this->entityManager->getRepository(ExpectedDate::class)->findOneBy(['subjectType' => $subjectType, 'subjectId' => $subjectId]);
    }

    public function expectedDates(): array
    {
        $dates = [];
        foreach ($this->entityManager->getRepository(ExpectedDate::class)->findAll() as $expected) {
            $dates[$expected->subjectType().':'.$expected->subjectId()] = $expected->expectedOn();
        }

        return $dates;
    }

    public function minimumBalance(): ?MinimumBalance
    {
        $minimum = $this->entityManager->getRepository(MinimumBalance::class)->findOneBy([]);

        return $minimum instanceof MinimumBalance ? $minimum : null;
    }

    public function forecastSetting(): ?ForecastSetting
    {
        if (false === $this->forecastSetting) {
            $setting = $this->entityManager->getRepository(ForecastSetting::class)->findOneBy([]);
            $this->forecastSetting = $setting instanceof ForecastSetting ? $setting : null;
        }

        return $this->forecastSetting;
    }

    public function pairing(string $subjectType, string $subjectId): ?DocumentPairing
    {
        return $this->entityManager->getRepository(DocumentPairing::class)->findOneBy(['subjectType' => $subjectType, 'subjectId' => $subjectId]);
    }

    public function pairings(?PairingState $state = null, ?string $plannedItemId = null): array
    {
        $query = $this->entityManager->createQueryBuilder()->select('p')->from(DocumentPairing::class, 'p');
        if ($state instanceof PairingState) {
            $query->andWhere('p.state = :state')->setParameter('state', $state);
        }
        if (null !== $plannedItemId) {
            $query->andWhere('IDENTITY(p.plannedItem) = :item')->setParameter('item', $plannedItemId);
        }

        /* @var list<DocumentPairing> */
        return $query->orderBy('p.createdAt')->addOrderBy('p.id')->getQuery()->getResult();
    }

    public function pairingsOfOccurrence(string $plannedItemId, \DateTimeImmutable $on): array
    {
        /* @var list<DocumentPairing> */
        return $this->entityManager->createQueryBuilder()
            ->select('p')->from(DocumentPairing::class, 'p')
            ->where('IDENTITY(p.plannedItem) = :item')->andWhere('p.occurrenceOn = :on')
            ->setParameter('item', $plannedItemId)->setParameter('on', $on, Types::DATE_IMMUTABLE)
            ->orderBy('p.createdAt')->addOrderBy('p.id')
            ->getQuery()->getResult();
    }

    public function pairingsOfCounterparty(string $counterpartyId): array
    {
        /* @var list<DocumentPairing> */
        return $this->entityManager->createQueryBuilder()
            ->select('p')->from(DocumentPairing::class, 'p')
            ->where('IDENTITY(p.counterparty) = :counterparty')->setParameter('counterparty', $counterpartyId)
            ->orderBy('p.createdAt')->addOrderBy('p.id')
            ->getQuery()->getResult();
    }

    public function pairedOccurrences(\DateTimeImmutable $from, \DateTimeImmutable $to): array
    {
        /* @var list<DocumentPairing> */
        return $this->entityManager->createQueryBuilder()
            ->select('p')->from(DocumentPairing::class, 'p')
            ->where('p.state IN (:states)')->andWhere('p.occurrenceOn >= :from')->andWhere('p.occurrenceOn <= :to')
            ->setParameter('states', [PairingState::Auto, PairingState::Confirmed])
            ->setParameter('from', $from, Types::DATE_IMMUTABLE)->setParameter('to', $to, Types::DATE_IMMUTABLE)
            ->getQuery()->getResult();
    }

    public function flush(): void
    {
        $this->entityManager->flush();
    }

    /**
     * Whether the records read before are all still managed: a clear detaches them and a removal
     * schedules one for deletion.
     *
     * @param list<object>|null $records
     *
     * @phpstan-assert-if-true list<object> $records
     */
    private function stillManaged(?array $records): bool
    {
        if (null === $records) {
            return false;
        }

        return array_all($records, fn (object $record): bool => $this->entityManager->contains($record));
    }

    private function forget(object $record): void
    {
        if ($record instanceof PlannedItem) {
            $this->plannedItems = null;
        }
        if ($record instanceof ForecastSetting) {
            $this->forecastSetting = $record;
        }
        if ($record instanceof Scenario) {
            $this->scenarios = null;
        }
    }
}
