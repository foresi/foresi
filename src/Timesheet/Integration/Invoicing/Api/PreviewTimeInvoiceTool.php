<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Timesheet\Integration\Invoicing\Api;

use Foresi\Shared\Contract\Mcp\ReadTool;
use Foresi\Shared\Contract\Mcp\StaffOnlyTool;
use Foresi\Shared\Contract\Mcp\ToolOutput;
use Foresi\Shared\Contract\Mcp\ToolRefusal;
use Foresi\Shared\Contract\Refused;

/**
 * What foresi_invoice_time would bill, as POST /api/v1/time-entries/invoice-preview writes it.
 */
final readonly class PreviewTimeInvoiceTool implements ReadTool, StaffOnlyTool
{
    public function __construct(private TimeInvoicePreviews $previews)
    {
    }

    public function name(): string
    {
        return 'foresi_preview_time_invoice';
    }

    public function title(): string
    {
        return 'Preview an invoice of logged time';
    }

    public function scope(): string
    {
        return 'time_entries:read';
    }

    public function description(): string
    {
        return 'Shows what foresi_invoice_time would bill with the same fields, writing nothing: the lines the billable time of the customer\'s projects in the period makes, each with its text, quantity in hours, unit, unit_price, amount, minutes and entry_ids, '
            .'the total without VAT and expected_total, the decimal to send to foresi_invoice_time so that it refuses when the time changes in between; left_out lists the timers that still run. '
            .'Show the lines and the total to the person before invoicing. Only an owner may (owner_only); the token needs invoices:read and hourly_rates:read as well, as it shows rates. '
            .'Refused when nothing is left (nothing), time has no rate (rate_missing, with missing: the projects and people without one) or the rates are in another currency than the firm\'s.';
    }

    public function inputSchema(): array
    {
        return $this->previews->schema();
    }

    public function call(array $arguments): ToolOutput
    {
        try {
            $preview = $this->previews->of($arguments);
        } catch (Refused $refused) {
            throw ToolRefusal::of($refused);
        }
        $lines = \is_array($preview['lines'] ?? null) ? \count($preview['lines']) : 0;

        return new ToolOutput($preview, \sprintf('The time makes %d lines. Nothing was invoiced.', $lines));
    }

    public function staffOnly(): bool
    {
        return true;
    }
}
