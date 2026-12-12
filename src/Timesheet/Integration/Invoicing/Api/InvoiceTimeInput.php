<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Timesheet\Integration\Invoicing\Api;

use Foresi\Shared\Contract\Operation\Field;
use Foresi\Shared\Contract\Operation\Operation;

/**
 * Invoices a customer's billable time of a period in one call, as the "Invoice
 * time" dialog and the new invoice form do: lines and prices from Timesheet.
 * POST /api/v1/time-entries/invoice-preview takes the same fields and writes nothing.
 */
#[Operation(
    name: 'time_entries.invoice',
    method: 'POST',
    path: '/api/v1/time-entries/invoice',
    tool: 'foresi_invoice_time',
    scope: 'time_entries:write',
    title: 'Invoice logged time',
    description: 'Issues an invoice of the billable time of a customer\'s projects in a period that is not invoiced yet, and marks that time invoiced: Foresi has no drafts, so the invoice gets its number at once. '
        .'Call foresi_preview_time_invoice with the same fields first, agree the lines and the total with the person, and send its total as expected_total: the invoice is then refused (total_changed) if time changed in between. '
        .'Lines and prices come from the time and the hourly rates, never from the caller; change a text afterwards with foresi_update_invoice without lines (the lines of an invoice of time are not replaced over the API, billed_work). '
        .'grouping makes one line per project, task (the default), person or entry; rounding rounds each entry up to 15 or 30 minutes, or none. Without project_ids all of the customer\'s projects count; entry_ids keeps only those entries. '
        .'Refused when nothing is left (nothing), time has no rate (rate_missing, with project_ids, person_ids and missing), rates are in another currency than the firm\'s (currencies, firm_currency), or the time changed meanwhile (time_changed, time_invoiced). '
        .'Only an owner may (owner_only); the token needs invoices:write as well. Moving the invoice to the trash frees its time.',
    status: 201,
    response: 'InvoiceDetail',
    staffOnly: true,
)]
final readonly class InvoiceTimeInput
{
    /**
     * @param list<string>|null $projectIds
     * @param list<string>|null $entryIds
     */
    public function __construct(
        #[Field('The id of the customer, the client of the projects.', format: 'uuid')]
        public string $customerId,
        #[Field('The first day of the period, YYYY-MM-DD, included.', format: 'date')]
        public string $from,
        #[Field('The last day of the period, YYYY-MM-DD, included.', format: 'date')]
        public string $until,
        #[Field('The ids of the customer\'s projects whose time is invoiced; all of the customer\'s projects when left out.', items: 'string')]
        public ?array $projectIds = null,
        #[Field('The ids of the time entries to invoice, a subset of what the preview lists; all of it when left out.', items: 'string')]
        public ?array $entryIds = null,
        #[Field('One line per project, task, person or entry.', enum: ['project', 'task', 'person', 'entry'])]
        public string $grouping = 'task',
        #[Field('Rounds each entry up to 15 or 30 minutes before its line adds them up, or none; the time logged stays as it is.', enum: ['none', '15', '30'])]
        public string $rounding = 'none',
        #[Field('The total without VAT the preview showed, a decimal such as "12500.00"; the invoice is refused (total_changed) when the time now makes another.')]
        public ?string $expectedTotal = null,
        #[Field('The issue date, YYYY-MM-DD; today when left out.', format: 'date')]
        public ?string $issueDate = null,
        #[Field('The due date, YYYY-MM-DD; the issue date plus the due days of the customer when left out.', format: 'date')]
        public ?string $dueDate = null,
        #[Field('The id of the series; the default series of invoices when left out.', format: 'uuid')]
        public ?string $seriesId = null,
        #[Field('How it is paid; the default of the customer when left out.', enum: ['bank_transfer', 'cash', 'card'])]
        public ?string $paymentMethod = null,
        #[Field('The IBAN of the firm\'s account to pay to; the primary account of the firm when left out.', maxLength: 34)]
        public ?string $bankAccount = null,
        #[Field('The customer\'s order number; empty for none.', maxLength: 64)]
        public ?string $orderNumber = null,
        #[Field('What the invoice is for, shown in the lists; the text of the first line when left out.', maxLength: 2000)]
        public ?string $description = null,
        #[Field('The text printed above the lines; the firm\'s default when left out.', maxLength: 2000)]
        public ?string $textBefore = null,
        #[Field('The text printed below the lines; the firm\'s default when left out.', maxLength: 2000)]
        public ?string $textAfter = null,
        #[Field('The language of the document; the customer\'s when left out.', enum: ['cs', 'en'])]
        public ?string $language = null,
    ) {
    }
}
