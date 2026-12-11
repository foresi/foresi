<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Timesheet\Integration\Invoicing\Api;

use Foresi\Shared\Contract\Operation\OperationHandler;
use Foresi\Shared\Contract\Operation\OperationOutput;

/**
 * time_entries.invoice: the invoice issued, as POST /api/v1/invoices answers it.
 */
final readonly class InvoiceTimeHandler implements OperationHandler
{
    public function __construct(private TimeInvoiceApi $api)
    {
    }

    public static function input(): string
    {
        return InvoiceTimeInput::class;
    }

    public function handle(object $input): OperationOutput
    {
        \assert($input instanceof InvoiceTimeInput);

        return $this->api->invoice($input);
    }
}
