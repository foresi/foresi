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
        return 'Invoices: there are no drafts. Creating an invoice issues it with its next number, so agree the customer, dates, currency and lines with the person first. Marking one sent cannot be undone. Preview a recurring invoice first. Record a payment only when the person says it was received; e-mail an invoice only when they ask, naming the recipients. Send an idempotency_key with both, the same on retry.';
    }
}
