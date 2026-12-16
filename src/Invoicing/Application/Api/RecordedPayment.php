<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Invoicing\Application\Api;

/**
 * A payment recorded over the API: its id and, for an advance invoice, the tax
 * document it issued, or that one is due and waits to be issued by hand.
 */
final readonly class RecordedPayment
{
    public function __construct(
        public string $paymentId,
        public ?string $taxDocumentId = null,
        public ?string $taxDocumentNumber = null,
        public bool $taxDocumentWaiting = false,
    ) {
    }
}
