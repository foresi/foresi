<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Invoicing\Application\Api;

use Foresi\Invoicing\Domain\Payment;
use Foresi\Shared\Contract\Operation\Field;
use Foresi\Shared\Contract\Operation\Operation;

/**
 * Records a payment received on a sales invoice over the API and MCP, as the Pay
 * dialog does. A book entry: no money moves.
 */
#[Operation(
    name: 'payments.record',
    method: 'POST',
    path: '/api/v1/invoices/{invoiceId}/payments',
    tool: 'foresi_record_payment',
    scope: 'payments:write',
    title: 'Record a payment of an invoice',
    description: 'Records that the customer paid a sales invoice or an advance invoice outside Foresi, such as cash or a transfer not matched from the bank; it moves no money. The amount is what is still to pay when left out, and the day today. A part payment is fine; more than is still to pay is refused with overpaid, and an invoice with nothing left to pay with already_paid, unless allow_overpayment is true. A payment of an advance invoice on which VAT arises issues its tax document in the same step, named in tax_document; tax_document_waiting is true when a rule refused it and it waits to be issued by hand in Foresi. The idempotency_key is required: send the same key when you retry, never a new one, or the payment is recorded twice. Record a payment only when the person says it was received. Undo it with foresi_cancel_payment.',
    status: 201,
    response: 'RecordedPayment',
    staffOnly: true,
    requiresIdempotencyKey: true,
)]
final readonly class RecordPaymentInput
{
    public function __construct(
        #[Field('The id of the invoice that was paid.', format: 'uuid')]
        public string $invoiceId,
        #[Field('The amount received, a decimal in the currency of the invoice such as "1210.50"; what is still to pay when left out.')]
        public ?string $amount = null,
        #[Field('The day it was received, YYYY-MM-DD, not after today; today when left out.', format: 'date')]
        public ?string $receivedOn = null,
        #[Field('How it was paid; the payment method of the invoice when left out.', enum: ['bank_transfer', 'cash', 'card'])]
        public ?string $method = null,
        #[Field('A note kept with the payment.', maxLength: Payment::MAX_NOTE)]
        public ?string $note = null,
        #[Field('Whether more than is still to pay may be recorded, such as a customer who paid too much; false by default.')]
        public bool $allowOverpayment = false,
    ) {
    }
}
