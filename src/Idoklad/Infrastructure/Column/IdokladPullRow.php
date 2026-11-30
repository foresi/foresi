<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Idoklad\Infrastructure\Column;

/**
 * A list of iDoklad the latest pull read, by its name, and how many records it gave.
 */
final readonly class IdokladPullRow
{
    public function __construct(public string $resource, public string $label, public int $records)
    {
    }
}
