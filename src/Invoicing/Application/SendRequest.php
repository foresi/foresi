<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Invoicing\Application;

use Foresi\Invoicing\Domain\SendPurpose;

/**
 * What the send dialog asks for: the addresses as typed, and the subject and body
 * as shown, already filled in. {link} marks where the link goes, and it is the
 * only token: any other brace is text. A reminder names which one of the invoice
 * it is, so the same step is never queued twice. Work without a signed-in person,
 * such as the daily run of recurring invoices, names whom it sends for.
 *
 * The API asks for two more checks the screen leaves out: every address must be
 * one the customer's contact holds, and an invoice that went out or waits to is
 * not sent again unless the caller says so.
 */
final readonly class SendRequest
{
    /**
     * @param list<string> $to
     * @param list<string> $cc
     * @param bool         $copyToMe     a copy with a link of its own to the firm's contact
     *                                   address, or to the signed-in user's when it has none
     * @param int|null     $reminderStep for a reminder, which one of the invoice, from 1
     * @param string|null  $onBehalfOf   the user a send of the system is made for, whose address
     *                                   takes the copy when the firm has no contact address; the
     *                                   send itself stays the system's, in the log and the budgets
     * @param bool         $contactOnly  every address in To and Cc must be one of the customer's
     *                                   contact, or the one the document copied from it
     * @param bool         $firstOnly    refused while a send of the invoice waits to go out, or
     *                                   after one went out
     */
    public function __construct(
        public string $invoiceId,
        public array $to,
        public array $cc,
        public bool $copyToMe,
        public string $subject,
        public string $body,
        public SendPurpose $purpose = SendPurpose::Invoice,
        public ?int $reminderStep = null,
        public ?string $onBehalfOf = null,
        public bool $contactOnly = false,
        public bool $firstOnly = false,
    ) {
    }
}
