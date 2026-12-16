<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Privacy\Application;

/**
 * How many records of one kind a module keeps about a person.
 */
final readonly class Finding
{
    public function __construct(
        public string $module,
        public string $record,
        public int $count,
    ) {
    }
}
