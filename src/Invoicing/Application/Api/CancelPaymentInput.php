<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Invoicing\Application\Api;

use Foresi\Shared\Contract\Operation\Field;
use Foresi\Shared\Contract\Operation\Operation;

/**
 * Cancels a payment recorded by hand over the API and MCP, as removing it from
 * the invoice's panel does.
 */
#[Operation(
    name: 'payments.cancel',
    method: 'POST',
    path: '/api/v1/payments/{paymentId}/cancel',
    tool: 'foresi_cancel_payment',
    scope: 'payments:write',
    title: 'Cancel a payment',
    description: 'Cancels a payment recorded by hand, such as one recorded by mistake: the invoices it paid are as unpaid as before, and the payment stays, cancelled, in the log. A tax document the payment issued on an advance invoice goes to the trash when the customer never got it, and is corrected by a corrective tax document when they did; tax_documents names each with what happened to it. A payment matched from the bank is refused with bank_matched: undo it on the bank screen in Foresi. One cancelled already is refused with cancelled. Ask the person before you call it. Find the id with foresi_search_payments.',
    destructive: true,
    response: 'CancelledPayment',
    staffOnly: true,
)]
final readonly class CancelPaymentInput
{
    public function __construct(
        #[Field('The id of the payment.', format: 'uuid')]
        public string $paymentId,
    ) {
    }
}
