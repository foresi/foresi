<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Shared\Contract\Privacy;

/**
 * What a module's erasure did with each of its found records (ADR 0058).
 *
 * @since module API 3.21
 */
final readonly class ErasureOutcome
{
    /** @var list<RecordErasure> */
    public array $records;

    public function __construct(RecordErasure ...$records)
    {
        $this->records = array_values($records);
    }

    /**
     * @return list<RecordErasure>
     */
    public function retained(): array
    {
        return array_values(array_filter($this->records, static fn (RecordErasure $record): bool => ErasureResult::Retained === $record->result));
    }
}
