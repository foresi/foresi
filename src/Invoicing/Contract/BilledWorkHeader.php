<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Invoicing\Contract;

/**
 * The header of an invoice of billed work, as POST /api/v1/invoices takes its
 * fields (since module API 3.14): each null takes what a new invoice of the
 * firm for the customer starts with. Invoicing reads and refuses the values.
 */
final readonly class BilledWorkHeader
{
    public function __construct(
        public ?string $issueDate = null,
        public ?string $dueDate = null,
        public ?string $seriesId = null,
        public ?string $paymentMethod = null,
        public ?string $bankAccount = null,
        public ?string $orderNumber = null,
        public ?string $description = null,
        public ?string $textBefore = null,
        public ?string $textAfter = null,
        public ?string $language = null,
    ) {
    }
}
