<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Invoicing\Application;

/**
 * An invoice that is due for its next reminder: its customer's contact, which
 * one it would be, and the firm's day of the previous one, if any.
 */
final readonly class RemindableInvoice
{
    public function __construct(
        public string $invoiceId,
        public string $customerId,
        public int $nextStep,
        public ?\DateTimeImmutable $lastReminderOn,
    ) {
    }
}
