<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Invoicing\Contract;

/**
 * What a template imported from another system has issued there: how many
 * invoices and the date of the last one. Its first issue date may have passed;
 * the next date goes on after the last one, or after the day the other system
 * restarted the schedule when that is later.
 *
 * Since module API 4.0.
 */
final readonly class RecurringHistory
{
    /**
     * @param string                  $importedFrom the identifier of the template in the system it was imported from
     * @param \DateTimeImmutable|null $restartedOn  the day the other system restarted the schedule on, its first issue date
     */
    public function __construct(
        public string $importedFrom,
        public int $issuedCount,
        public ?\DateTimeImmutable $lastOccurrence,
        public ?\DateTimeImmutable $restartedOn = null,
    ) {
    }
}
