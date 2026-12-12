<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Invoicing\Infrastructure\Mcp;

use Foresi\Shared\Contract\Mcp\ServerInstructions;

/**
 * What an MCP client is told about the invoice tools.
 */
final readonly class InvoicingMcpInstructions implements ServerInstructions
{
    public function instructions(): string
    {
        return 'Invoices: there are no drafts. Creating an invoice issues it with the next number of its series, so agree the customer, the dates and the lines with the person first. Marking an invoice as sent cannot be undone. Preview a recurring invoice before you create it. Record a payment only when the person says it was received, always with an idempotency_key, and the same key when you retry.';
    }
}
