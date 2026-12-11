<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Timesheet\Integration\Invoicing\Api;

use Foresi\Invoicing\Contract\BilledWork;
use Foresi\Invoicing\Contract\BilledWorkDraft;
use Foresi\Invoicing\Contract\BilledWorkHeader;
use Foresi\Invoicing\Contract\BilledWorkInvoices;
use Foresi\Invoicing\Contract\BilledWorkOrigin;
use Foresi\Shared\Application\Api\ScopeGuard;
use Foresi\Shared\Contract\Operation\OperationOutput;
use Foresi\Shared\Domain\Money;
use Foresi\Shared\Domain\MoneyFormat;
use Foresi\Shared\Infrastructure\Api\JsonValues;
use Foresi\Timesheet\Application\TimeEntries;
use Foresi\Timesheet\Integration\Invoicing\BilledTime;
use Foresi\Timesheet\Integration\Invoicing\LineGrouping;
use Foresi\Timesheet\Integration\Invoicing\SelectedLine;
use Foresi\Timesheet\Integration\Invoicing\TimeCandidate;
use Foresi\Timesheet\Integration\Invoicing\TimeBilledWork;
use Foresi\Timesheet\Integration\Invoicing\TimeInvoiceOrigin;
use Foresi\Timesheet\Integration\Invoicing\TimeInvoicing;
use Foresi\Timesheet\Integration\Invoicing\TimeInvoicingRefused;
use Foresi\Timesheet\Integration\Invoicing\TimeLine;
use Foresi\Timesheet\Integration\Invoicing\TimeRounding;
use Foresi\Timesheet\Integration\Invoicing\TimeScope;
use Foresi\Timesheet\Integration\Invoicing\TimeSelection;
use Foresi\Work\Application\ProjectRow;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Logged time invoiced over the API and MCP (ADR 0032), with the use cases of
 * the "Invoice time" dialog: the time and its rates make the lines, never the
 * caller. The preview and the issue read the same fields, so what the preview
 * shows is what the invoice bills while the time stays as it is.
 */
final readonly class TimeInvoiceApi
{
    /** The scopes of the preview, which shows rates. */
    public const array PREVIEW_SCOPES = ['invoices:read', 'time_entries:read', 'hourly_rates:read'];
    /** The scope of the invoice beside the operation's own, time_entries:write. */
    public const string INVOICE_SCOPE = 'invoices:write';

    public function __construct(
        private TimeInvoicing $invoicing,
        private TimeEntries $entries,
        private BilledWorkInvoices $invoices,
        private ScopeGuard $scopes,
        private TranslatorInterface $translator,
    ) {
    }

    /**
     * What an invoice of the time would bill, writing nothing.
     *
     * @return array<string, mixed>
     *
     * @throws TimeInvoicingRefused
     */
    public function preview(InvoiceTimeInput $input): array
    {
        foreach (self::PREVIEW_SCOPES as $scope) {
            $this->require($scope);
        }
        [$scope, $selection, $lines] = $this->chosen($input);
        $total = $this->total($lines);

        return [
            'customer_id' => $scope->clientId,
            'from' => $input->from,
            'until' => $input->until,
            'project_ids' => $scope->projectIds,
            'currency' => $selection->currency->code(),
            'lines' => array_map(static fn (SelectedLine $line, TimeLine $time): array => [
                'text' => $line->text,
                'quantity' => $line->hours->toDecimal(),
                'unit' => $line->unit,
                'unit_price' => JsonValues::money($line->rate),
                'amount' => JsonValues::money($time->amount()),
                'minutes' => $time->minutes(),
                'entry_ids' => array_map(static fn (BilledTime $billed): string => $billed->time->entryId, $time->entries),
            ], $selection->lines, $lines),
            'total' => JsonValues::money($total),
            'expected_total' => $this->decimal($total),
            'left_out' => array_map(static fn (string $id): array => ['entry_id' => $id, 'reason' => 'timer_running'], $this->invoicing->running($scope)),
        ];
    }

    /**
     * Issues the invoice of the time and bills the time in the same transaction.
     *
     * @throws TimeInvoicingRefused
     */
    public function invoice(InvoiceTimeInput $input): OperationOutput
    {
        $this->require(self::INVOICE_SCOPE);
        [, $selection, $lines] = $this->chosen($input);
        if (null !== $input->expectedTotal) {
            $expected = trim($input->expectedTotal);
            if (1 !== preg_match('/^[0-9]{1,13}(\.[0-9]{1,2})?\z/', $expected)) {
                throw new TimeInvoicingRefused('total_invalid');
            }
            $total = $this->total($lines);
            if (!Money::of($expected, $total->currency())->equals($total)) {
                throw new TimeInvoicingRefused('total_changed', ['expected_total' => $expected, 'total' => $this->decimal($total)]);
            }
        }

        return $this->invoices->issue($this->work($selection), 'api', new BilledWorkHeader(
            $input->issueDate,
            $input->dueDate,
            $input->seriesId,
            $input->paymentMethod,
            $input->bankAccount,
            $input->orderNumber,
            $input->description,
            $input->textBefore,
            $input->textAfter,
            $input->language,
        ));
    }

    /**
     * @return array{TimeScope, TimeSelection, list<TimeLine>}
     *
     * @throws TimeInvoicingRefused
     */
    private function chosen(InvoiceTimeInput $input): array
    {
        $from = $this->day($input->from);
        $until = $this->day($input->until);
        if ($from > $until) {
            throw new TimeInvoicingRefused('date');
        }
        $own = array_values(array_map(
            static fn (ProjectRow $row): string => $row->id,
            array_filter($this->invoicing->projects(), static fn (ProjectRow $row): bool => $row->clientId === $input->customerId),
        ));
        $projectIds = $own;
        if (null !== $input->projectIds) {
            $outside = array_values(array_diff($input->projectIds, $own));
            if ([] !== $outside) {
                throw new TimeInvoicingRefused('projects_outside', ['project_ids' => $outside]);
            }
            $projectIds = array_values(array_unique($input->projectIds));
        }
        $scope = new TimeScope($input->customerId, $projectIds, $from, $until);
        $candidates = array_map(static fn (TimeCandidate $candidate): string => $candidate->entry->id, $this->invoicing->candidates($scope));
        $entryIds = $candidates;
        if (null !== $input->entryIds) {
            $outside = array_values(array_diff($input->entryIds, $candidates));
            if ([] !== $outside) {
                throw new TimeInvoicingRefused('entries_outside', ['entry_ids' => $outside]);
            }
            $entryIds = array_values(array_unique($input->entryIds));
        }
        $lines = $this->invoicing->lines($scope, $entryIds, LineGrouping::from($input->grouping), TimeRounding::from($input->rounding));
        $selection = $this->invoicing->selection($scope, $lines, $this->translator->trans('timesheet.invoice.unit'), $this->translator->trans('format.date'));

        return [$scope, $selection, $lines];
    }

    /**
     * The selection as the work Invoicing issues: no session keeps it, so the
     * reference only names it for this one issue.
     */
    private function work(TimeSelection $selection): BilledWork
    {
        $entries = $this->entries;

        return new class($selection, $entries) implements BilledWork {
            public function __construct(private readonly TimeSelection $selection, private readonly TimeEntries $entries)
            {
            }

            public function draft(string $reference): BilledWorkDraft
            {
                return TimeBilledWork::draftOf($this->selection, $reference);
            }

            public function origin(string $reference, array $sources): BilledWorkOrigin
            {
                return new TimeInvoiceOrigin($this->selection, $sources, $this->entries);
            }
        };
    }

    /**
     * @param list<TimeLine> $lines
     */
    private function total(array $lines): Money
    {
        return array_reduce(\array_slice($lines, 1), static fn (Money $sum, TimeLine $line): Money => $sum->plus($line->amount()), $lines[0]->amount());
    }

    private function decimal(Money $money): string
    {
        return MoneyFormat::decimal($money);
    }

    private function day(string $value): \DateTimeImmutable
    {
        $day = \DateTimeImmutable::createFromFormat('!Y-m-d', $value);
        if (!$day instanceof \DateTimeImmutable || $day->format('Y-m-d') !== $value) {
            throw new TimeInvoicingRefused('date');
        }

        return $day;
    }

    private function require(string $scope): void
    {
        if (!$this->scopes->allows($scope)) {
            throw new TimeInvoicingRefused('insufficient_scope', ['scope' => $scope]);
        }
    }
}
