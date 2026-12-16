<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Privacy\Infrastructure\Doctrine;

use Doctrine\ORM\EntityManagerInterface;
use Foresi\Audit\Domain\AuditEntry;
use Foresi\Privacy\Application\Export\RecordHistories;

/**
 * The audit entries whose entity is one of the records, read in batches.
 */
final readonly class DoctrineRecordHistories implements RecordHistories
{
    /** How many ids one query names. */
    private const int BATCH = 500;

    public function __construct(private EntityManagerInterface $em)
    {
    }

    public function of(array $ids): array
    {
        $histories = [];
        foreach (array_chunk(array_values(array_unique($ids)), self::BATCH) as $batch) {
            /** @var list<AuditEntry> $entries */
            $entries = $this->em
                ->createQuery('SELECT a FROM '.AuditEntry::class.' a WHERE a.entityId IN (:ids) ORDER BY a.occurredAt ASC, a.id ASC')
                ->setParameter('ids', $batch)
                ->getResult();
            foreach ($entries as $entry) {
                $histories[$entry->entityId()][] = [
                    'at' => $entry->occurredAt()->format(\DATE_ATOM),
                    'action' => $entry->action()->value,
                    'actor' => ['kind' => $entry->actorKind()->value, 'user_id' => $entry->userId()],
                    'changes' => $entry->changes(),
                ];
            }
        }

        return $histories;
    }
}
