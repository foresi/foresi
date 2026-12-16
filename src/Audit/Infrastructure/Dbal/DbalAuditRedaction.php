<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Audit\Infrastructure\Dbal;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\EntityManagerInterface;
use Foresi\Audit\Application\AuditRedaction;
use Foresi\Audit\Application\RedactableEntry;

/**
 * The privileged path of ADR 0062: plain SQL on audit_entry, past the audit
 * listener that refuses every change through the ORM. It runs only inside
 * the transaction of an erasure, which it never commits itself; the redacted
 * fields must be the fields the entry had.
 */
final readonly class DbalAuditRedaction implements AuditRedaction
{
    /** Ids per query, below the parameter limits of SQLite and PostgreSQL. */
    private const int CHUNK = 400;

    public function __construct(private EntityManagerInterface $em)
    {
    }

    public function entriesOf(array $ids): array
    {
        $this->em->flush();
        $entries = [];
        foreach (array_chunk(array_values(array_unique($ids)), self::CHUNK) as $chunk) {
            $rows = $this->em->getConnection()->fetchAllAssociative(
                'SELECT id, entity_class, entity_id, root_class, root_id, changes, occurred_at FROM audit_entry WHERE entity_id IN (:ids) OR root_id IN (:ids)',
                ['ids' => $chunk],
                ['ids' => ArrayParameterType::STRING],
            );
            foreach ($rows as $row) {
                $entries[self::text($row['id'])] = $row;
            }
        }
        uasort($entries, static fn (array $a, array $b): int => [self::text($a['occurred_at']), self::text($a['id'])] <=> [self::text($b['occurred_at']), self::text($b['id'])]);

        return array_values(array_map(static fn (array $row): RedactableEntry => new RedactableEntry(
            self::text($row['id']),
            self::text($row['entity_class']),
            self::text($row['entity_id']),
            self::text($row['root_class']),
            self::text($row['root_id']),
            self::changes($row['changes']),
        ), $entries));
    }

    public function redact(RedactableEntry $entry, array $changes): void
    {
        if (array_keys($changes) !== array_keys($entry->changes)) {
            throw new \LogicException('A redaction replaces values; it keeps the fields of the entry.');
        }
        if (!$this->em->getConnection()->isTransactionActive()) {
            throw new \LogicException('The audit log is redacted only inside the transaction of an erasure.');
        }
        $this->em->getConnection()->update('audit_entry', ['changes' => $changes], ['id' => $entry->id], ['changes' => Types::JSON]);
    }

    private static function text(mixed $value): string
    {
        return \is_string($value) ? $value : throw new \UnexpectedValueException('An audit entry holds a column that is no text.');
    }

    /**
     * @return array<string, array<mixed>>
     */
    private static function changes(mixed $json): array
    {
        $decoded = json_decode(self::text($json), true, flags: \JSON_THROW_ON_ERROR);
        $changes = [];
        foreach (\is_array($decoded) ? $decoded : [] as $field => $pair) {
            if (!\is_string($field) || !\is_array($pair)) {
                throw new \UnexpectedValueException('An audit entry holds changes that are no field with an [old, new] pair.');
            }
            $changes[$field] = $pair;
        }

        return $changes;
    }
}
