<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Banking\Application\Query;

use Foresi\Banking\Application\MovementRow;

/**
 * A slice of the bank movements, the latest recorded first, and whether more
 * follows it. The next slice starts after the id of the last row.
 */
final readonly class MovementSlice
{
    /**
     * @param list<MovementRow> $rows
     */
    public function __construct(public array $rows, public bool $hasMore)
    {
    }

    public function lastId(): ?string
    {
        return [] === $this->rows ? null : $this->rows[\count($this->rows) - 1]->id;
    }
}
