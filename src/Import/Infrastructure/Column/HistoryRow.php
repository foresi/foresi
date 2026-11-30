<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Import\Infrastructure\Column;

use Foresi\Import\Domain\Import;

/**
 * An import as a row of the history: the import, who started it and the records it is of, as
 * the screen names them, and its state as a badge.
 */
final readonly class HistoryRow
{
    /**
     * @param array{label: string, tone: string} $state
     */
    public function __construct(
        public Import $import,
        public string $who,
        public string $target,
        public string $mode,
        public array $state,
    ) {
    }

    /**
     * A count of what the import did, once it ran.
     */
    public function ran(int $count): ?int
    {
        return $this->import->startedAt() instanceof \DateTimeImmutable ? $count : null;
    }
}
