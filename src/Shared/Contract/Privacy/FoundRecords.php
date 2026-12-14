<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Shared\Contract\Privacy;

/**
 * The records a module found about a data subject (ADR 0058), each once: a
 * record found for several reasons keeps the first.
 *
 * @since module API 3.21
 */
final readonly class FoundRecords implements \Countable
{
    /** @var list<FoundRecord> */
    private array $records;

    public function __construct(FoundRecord ...$records)
    {
        $unique = [];
        foreach ($records as $record) {
            $unique[$record->record."\0".$record->id] ??= $record;
        }
        $this->records = array_values($unique);
    }

    /**
     * @return list<FoundRecord>
     */
    public function all(): array
    {
        return $this->records;
    }

    /**
     * @return list<FoundRecord> the found records of one kind
     */
    public function of(string $record): array
    {
        return array_values(array_filter($this->records, static fn (FoundRecord $found): bool => $found->record === $record));
    }

    public function isEmpty(): bool
    {
        return [] === $this->records;
    }

    public function count(): int
    {
        return \count($this->records);
    }
}
