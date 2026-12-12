<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Timesheet\Integration\Invoicing;

use Foresi\Shared\Contract\RefusalKind;
use Foresi\Shared\Contract\Refused;

/**
 * Why time is not taken to an invoice; the reason is the last part of a
 * translation key under timesheet.invoice.refused on the screens, and the code
 * of the API and MCP, which answer not_allowed as owner_only.
 */
final class TimeInvoicingRefused extends \DomainException implements Refused
{
    public const array REASONS = ['not_allowed', 'client', 'nothing', 'rate_missing', 'currencies', 'firm_currency', 'country', 'too_many_lines', 'date', 'projects_outside', 'entries_outside', 'total_invalid', 'total_changed', 'insufficient_scope'];

    /** What the data does not allow now: 409. */
    private const array CONFLICTS = ['nothing', 'rate_missing', 'currencies', 'firm_currency', 'country', 'too_many_lines', 'total_changed'];

    /** The input field a reason is about, where it is always the same one. */
    private const array FIELDS = ['client' => 'customerId', 'date' => 'from', 'projects_outside' => 'projectIds', 'entries_outside' => 'entryIds', 'total_invalid' => 'expectedTotal'];

    /** For people and agents; never quoting what someone wrote. */
    private const array MESSAGES = [
        'not_allowed' => 'Only an owner of the organisation invoices time.',
        'client' => 'Choose the customer whose time is invoiced.',
        'nothing' => 'No billable time of the customer\'s projects in the period is left to invoice.',
        'rate_missing' => 'Some time has no hourly rate: set one on the project, the client or the person (project_ids and person_ids list them), or leave that time out.',
        'currencies' => 'The rates of the time are in more than one currency; an invoice has one.',
        'firm_currency' => 'The rates of the time are not in the currency the firm invoices in.',
        'country' => 'The country of the firm has no invoicing rules in Foresi.',
        'too_many_lines' => 'The time makes more lines than an invoice holds; group it by project or invoice a shorter period.',
        'date' => 'from and until are days YYYY-MM-DD, from not after until.',
        'projects_outside' => 'Some projects are not projects of the customer (project_ids lists them).',
        'entries_outside' => 'Some entries are not billable time of the customer\'s projects in the period that is left to invoice (entry_ids lists them).',
        'total_invalid' => 'expected_total is a decimal number with at most two decimals, such as "12500.00".',
        'insufficient_scope' => 'The token lacks a scope invoicing time needs: invoices:write and time_entries:write to invoice it; invoices:read, time_entries:read and hourly_rates:read to preview it.',
        'total_changed' => 'The total is no longer the one expected: time was logged, changed or invoiced since the preview. Preview again.',
    ];

    /**
     * @param array<string, scalar|list<scalar>|null> $details what the API answers with it, such as the ids refused
     */
    public function __construct(public readonly string $reason, private readonly array $details = [])
    {
        if (!\in_array($reason, self::REASONS, true)) {
            throw new \InvalidArgumentException(\sprintf('Unknown reason "%s".', $reason));
        }
        parent::__construct(self::MESSAGES[$reason]);
    }

    public function reason(): string
    {
        return 'not_allowed' === $this->reason ? 'owner_only' : $this->reason;
    }

    public function kind(): RefusalKind
    {
        return match (true) {
            'not_allowed' === $this->reason, 'insufficient_scope' === $this->reason => RefusalKind::Forbidden,
            \in_array($this->reason, self::CONFLICTS, true) => RefusalKind::Conflict,
            default => RefusalKind::Invalid,
        };
    }

    public function field(): ?string
    {
        return self::FIELDS[$this->reason] ?? null;
    }

    public function details(): array
    {
        return $this->details;
    }
}
