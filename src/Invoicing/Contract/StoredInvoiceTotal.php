<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Invoicing\Contract;

use Foresi\Shared\Domain\Money;

/**
 * One stored document: its day of issue and what it leaves to pay.
 *
 * Since module API 4.0.
 */
final readonly class StoredInvoiceTotal
{
    public function __construct(public string $invoiceId, public \DateTimeImmutable $issueDate, public Money $payable)
    {
    }
}
