<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Idoklad\Infrastructure\Column;

/**
 * A section of the report of a check or a run, by its name, and how its records ended.
 */
final readonly class IdokladStageRow
{
    /**
     * @param array<string, int> $counts by outcome
     */
    public function __construct(public string $stage, public string $label, private array $counts)
    {
    }

    public function count(string $outcome): int
    {
        return $this->counts[$outcome] ?? 0;
    }
}
