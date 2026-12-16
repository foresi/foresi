<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Timesheet\Infrastructure\Doctrine;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\LockMode;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\EntityManagerInterface;
use Foresi\Identity\Domain\Membership;
use Foresi\Shared\Domain\Id;
use Foresi\Timesheet\Application\TimeEntries;
use Foresi\Timesheet\Domain\TimeEntry;

final readonly class DoctrineTimeEntries implements TimeEntries
{
    public function __construct(private EntityManagerInterface $entityManager)
    {
    }

    public function entry(string $id): ?TimeEntry
    {
        return Id::isValid($id) ? $this->entityManager->getRepository(TimeEntry::class)->findOneBy(['id' => $id]) : null;
    }

    public function running(Membership $membership): ?TimeEntry
    {
        return $this->entityManager->getRepository(TimeEntry::class)->findOneBy(['runningFor' => $membership->id()]);
    }

    public function onTasks(array $taskIds): array
    {
        $taskIds = array_values(array_filter($taskIds, Id::isValid(...)));

        return [] === $taskIds ? [] : $this->entityManager->getRepository(TimeEntry::class)->findBy(['task' => $taskIds], ['workedOn' => 'ASC', 'createdAt' => 'ASC', 'id' => 'ASC']);
    }

    public function lockForInvoicing(array $ids): array
    {
        $ids = array_values(array_filter($ids, Id::isValid(...)));
        if ([] === $ids) {
            return [];
        }
        // In the order of their ids, as every lock of them is taken, so two never wait on each other.
        /** @var list<TimeEntry> $entries */
        $entries = $this->entityManager->createQuery('SELECT e FROM '.TimeEntry::class.' e WHERE e.id IN (:ids) ORDER BY e.id')
            ->setParameter('ids', $ids, ArrayParameterType::STRING)
            ->setLockMode(LockMode::PESSIMISTIC_WRITE)
            ->getResult();
        $byId = [];
        foreach ($entries as $entry) {
            $byId[$entry->id()] = $entry;
        }

        return $byId;
    }

    public function lock(TimeEntry $entry): ?bool
    {
        $connection = $this->entityManager->getConnection();
        // One write that changes nothing takes the row until the transaction ends, on SQLite and PostgreSQL alike.
        $connection->executeStatement('UPDATE time_entry SET created_by = created_by WHERE id = :id', ['id' => $entry->id()]);
        $stored = $connection->fetchAssociative('SELECT invoice_line_id, deleted_at FROM time_entry WHERE id = :id', ['id' => $entry->id()]);

        return false === $stored || null !== $stored['deleted_at'] ? null : null !== $stored['invoice_line_id'];
    }

    public function idsInvoicedBy(string $invoiceId): array
    {
        if (!Id::isValid($invoiceId)) {
            return [];
        }
        /** @var list<string> $ids */
        $ids = $this->entityManager->createQuery('SELECT e.id FROM '.TimeEntry::class.' e WHERE e.invoiceId = :invoice')
            ->setParameter('invoice', $invoiceId)
            ->getSingleColumnResult();

        return $ids;
    }

    public function trashedBefore(\DateTimeImmutable $moment): array
    {
        /** @var list<TimeEntry> $entries */
        $entries = $this->entityManager->createQuery('SELECT e FROM '.TimeEntry::class.' e WHERE e.deletedAt IS NOT NULL AND e.deletedAt < :moment ORDER BY e.deletedAt ASC, e.id ASC')
            ->setParameter('moment', $moment, Types::DATETIME_IMMUTABLE)
            ->getResult();

        return $entries;
    }

    public function add(TimeEntry $entry): void
    {
        $this->entityManager->persist($entry);
    }

    public function remove(TimeEntry $entry): void
    {
        $this->entityManager->remove($entry);
    }

    public function flush(): void
    {
        $this->entityManager->flush();
    }
}
