<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Invoicing\Contract;

use Foresi\Shared\Contract\Operation\OperationOutput;
use Foresi\Shared\Contract\Refused;

/**
 * Issues an invoice of the work another module bills, for an operation of the
 * API of that module (since module API 3.14): what the "Invoice time" dialog and
 * the new invoice form do on the screens, in one call. Invoicing implements it.
 */
interface BilledWorkInvoices
{
    /**
     * Issues an invoice of the draft the module gives for the reference: its
     * lines and prices as they are, in its currency, to its customer, with the
     * header as POST /api/v1/invoices takes it. The module's origin records the
     * work in the transaction that issues the invoice; a refusal of the origin
     * refuses the issue, which then stores nothing and uses up no number.
     *
     * @return OperationOutput the invoice as POST /api/v1/invoices answers it, with its address
     *
     * @throws Refused as POST /api/v1/invoices refuses; billed_work_gone when the module has no draft for the reference, and the problem of the origin, such as time_changed, as a conflict
     */
    public function issue(BilledWork $work, string $reference, BilledWorkHeader $header): OperationOutput;
}
