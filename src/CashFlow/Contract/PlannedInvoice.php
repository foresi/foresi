<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\CashFlow\Contract;

/**
 * The invoice a flow waits for, not issued yet, such as of unbilled time:
 * the day it is planned on and where that day comes from. The flow is the
 * money, due after it. Since module API 4.5.
 */
final readonly class PlannedInvoice
{
    /**
     * @param \DateTimeImmutable|null $on the day the invoice is planned on; null when nothing gives it one (PlannedInvoiceSource::None)
     */
    public function __construct(
        public ?\DateTimeImmutable $on,
        public PlannedInvoiceSource $source,
    ) {
        if (($on instanceof \DateTimeImmutable) === (PlannedInvoiceSource::None === $source)) {
            throw new \InvalidArgumentException('A planned invoice has a day unless nothing gives it one.');
        }
    }
}
