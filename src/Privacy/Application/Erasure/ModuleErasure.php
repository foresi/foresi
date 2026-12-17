<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Privacy\Application\Erasure;

use Foresi\Shared\Contract\Privacy\ErasureResult;
use Foresi\Shared\Contract\Privacy\FoundRecord;
use Foresi\Shared\Contract\Privacy\RecordErasure;

/**
 * What the erasure of a person's data does, or did, with the records of one
 * module, which of them only mention the person, for the owner to read, and
 * which others the owner may delete whole or keep.
 */
final readonly class ModuleErasure
{
    /**
     * @param list<RecordErasure> $records
     * @param list<FoundRecord>   $mentions the records found because their text mentions the person
     * @param list<FoundRecord>   $choices  the other records the owner may delete whole, such as a mail server that signs in with the person's address; kept unless chosen
     */
    public function __construct(
        public string $module,
        public array $records,
        public array $mentions = [],
        public array $choices = [],
    ) {
    }

    /**
     * @return list<RecordErasure>
     */
    public function with(ErasureResult $result): array
    {
        return array_values(array_filter($this->records, static fn (RecordErasure $record): bool => $result === $record->result));
    }

    /**
     * @return array<string, array<string, int>> by record kind, how many records each result counts
     */
    public function counts(): array
    {
        $counts = [];
        foreach ($this->records as $record) {
            $counts[$record->record][$record->result->value] = ($counts[$record->record][$record->result->value] ?? 0) + 1;
        }
        ksort($counts);

        return $counts;
    }
}
