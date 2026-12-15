<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Invoicing\Contract;

/**
 * A recurring invoice an import recorded (since module API 4.0): its id and its
 * state, active, paused or ended.
 */
final readonly class ImportedRecurring
{
    public function __construct(public string $id, public string $state)
    {
    }
}
