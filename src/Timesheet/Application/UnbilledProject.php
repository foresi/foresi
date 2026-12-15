<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Timesheet\Application;

/**
 * The time of a project that is billable and not invoiced yet, and what it is worth.
 */
final readonly class UnbilledProject
{
    public function __construct(
        public string $projectId,
        public string $projectName,
        public ?string $clientId,
        public ?string $clientName,
        public UnbilledValue $value,
        public \DateTimeImmutable $firstWorkedOn,
        public \DateTimeImmutable $lastWorkedOn,
    ) {
    }
}
