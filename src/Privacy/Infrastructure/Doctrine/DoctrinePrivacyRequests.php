<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Privacy\Infrastructure\Doctrine;

use Doctrine\ORM\EntityManagerInterface;
use Foresi\Privacy\Application\PrivacyRequests;
use Foresi\Privacy\Domain\ErasedRecord;
use Foresi\Privacy\Domain\ErasureRun;
use Foresi\Privacy\Domain\HistoryErasure;
use Foresi\Privacy\Domain\PrivacyRequest;
use Foresi\Privacy\Domain\RequestState;
use Foresi\Shared\Contract\Privacy\ErasureResult;

final readonly class DoctrinePrivacyRequests implements PrivacyRequests
{
    /** A row of the ledger no later row of the same record follows: what was done with it last. */
    private const string LATEST = 'NOT EXISTS (SELECT l.id FROM '.ErasedRecord::class.' l WHERE l.requestId = e.requestId'
        .' AND l.module = e.module AND l.record = e.record AND l.recordId = e.recordId AND l.erasedAt > e.erasedAt)';

    public function __construct(private EntityManagerInterface $em)
    {
    }

    public function add(PrivacyRequest $request): void
    {
        $this->em->persist($request);
    }

    public function get(string $id): ?PrivacyRequest
    {
        return $this->em->find(PrivacyRequest::class, $id);
    }

    public function ofUser(string $userId): array
    {
        /* @var list<PrivacyRequest> */
        return $this->em->createQueryBuilder()->select('r')->from(PrivacyRequest::class, 'r')
            ->where('r.userId = :user')->setParameter('user', $userId)
            ->orderBy('r.receivedOn', \SortDirection::Descending)->addOrderBy('r.createdAt', \SortDirection::Descending)->addOrderBy('r.id', \SortDirection::Descending)
            ->getQuery()->getResult();
    }

    public function list(?RequestState $state = null): array
    {
        $query = $this->em->createQueryBuilder()->select('r')->from(PrivacyRequest::class, 'r');
        if (RequestState::Closed === $state) {
            $query->where('r.state = :state')->setParameter('state', $state->value)->orderBy('r.closedAt', \SortDirection::Descending)->addOrderBy('r.id', \SortDirection::Descending);
        } else {
            if (RequestState::Open === $state) {
                $query->where('r.state = :state')->setParameter('state', $state->value);
            }
            $query->orderBy('r.dueOn', \SortDirection::Ascending)->addOrderBy('r.createdAt', \SortDirection::Ascending)->addOrderBy('r.id', \SortDirection::Ascending);
        }

        /* @var list<PrivacyRequest> */
        return $query->getQuery()->getResult();
    }

    public function exportsExpiredBy(\DateTimeImmutable $now): array
    {
        /* @var list<PrivacyRequest> */
        return $this->em
            ->createQuery('SELECT r FROM '.PrivacyRequest::class.' r WHERE r.exportFileKey IS NOT NULL AND r.exportExpiresAt <= :now ORDER BY r.exportExpiresAt ASC, r.id ASC')
            ->setParameter('now', $now, 'datetime_immutable')
            ->getResult();
    }

    public function addErased(ErasedRecord $record): void
    {
        $this->em->persist($record);
    }

    public function erasedOf(string $requestId): array
    {
        /* @var list<ErasedRecord> */
        return $this->em
            ->createQuery('SELECT e FROM '.ErasedRecord::class.' e WHERE e.requestId = :request AND '.self::LATEST.' ORDER BY e.module ASC, e.record ASC, e.recordId ASC')
            ->setParameter('request', $requestId)
            ->getResult();
    }

    public function retentionEnded(\DateTimeImmutable $today): array
    {
        /* @var list<ErasedRecord> */
        return $this->em
            ->createQuery('SELECT e FROM '.ErasedRecord::class.' e WHERE e.result = :retained AND e.retainedUntil < :today AND '.self::LATEST
                .' ORDER BY e.requestId ASC, e.module ASC, e.record ASC, e.recordId ASC')
            ->setParameter('retained', ErasureResult::Retained)
            ->setParameter('today', $today->setTime(0, 0), 'date_immutable')
            ->getResult();
    }

    public function addHistoryErasure(HistoryErasure $erasure): void
    {
        $this->em->persist($erasure);
    }

    public function historyErasures(string $requestId): int
    {
        $count = $this->em
            ->createQuery('SELECT COUNT(h.id) FROM '.HistoryErasure::class.' h WHERE h.requestId = :request')
            ->setParameter('request', $requestId)
            ->getSingleScalarResult();

        return (int) $count;
    }

    public function addRun(ErasureRun $run): void
    {
        $this->em->persist($run);
    }

    public function knownRuns(array $ids): array
    {
        $known = [];
        foreach (array_chunk(array_values(array_unique($ids)), 500) as $chunk) {
            /** @var list<string> $found */
            $found = $this->em
                ->createQuery('SELECT r.id FROM '.ErasureRun::class.' r WHERE r.id IN (:ids)')
                ->setParameter('ids', $chunk)
                ->getSingleColumnResult();
            $known = [...$known, ...$found];
        }

        return $known;
    }

    public function lastRun(string $requestId): ?ErasureRun
    {
        return $this->em->getRepository(ErasureRun::class)->findOneBy(['requestId' => $requestId], ['ranAt' => 'DESC']);
    }
}
