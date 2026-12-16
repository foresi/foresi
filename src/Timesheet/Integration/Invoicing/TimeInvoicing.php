<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Timesheet\Integration\Invoicing;

use Foresi\Identity\Application\OwnerCheck;
use Foresi\Invoicing\Contract\BilledWorkDraft;
use Foresi\Invoicing\Contract\InvoicingCountry;
use Foresi\Party\Application\InstanceFirm;
use Foresi\Shared\Domain\Currency;
use Foresi\Shared\Domain\Money;
use Foresi\Timesheet\Application\TimeEntryRow;
use Foresi\Timesheet\Application\TimeQueries;
use Foresi\Timesheet\Application\TimeReportFilter;
use Foresi\Work\Contract\ProjectDirectory;
use Foresi\Work\Contract\ProjectSummary;
use Symfony\Component\DependencyInjection\Attribute\AutowireIterator;

/**
 * Taking time to an invoice (Harvest, Clockify): an owner picks the
 * client, some of its projects and a period, and gets the time there that is
 * billable, finished and not invoiced yet, each entry with the rate the firm
 * bills it at. The entries ticked, grouped and rounded as chosen, become the
 * lines of a new invoice form; issuing it locks them (TimeInvoiceOrigin).
 *
 * Every ticked entry needs a rate, and every rate the currency the firm
 * invoices in: a mix is refused, never converted.
 */
final readonly class TimeInvoicing
{
    /**
     * @param iterable<InvoicingCountry> $countries the rules of the countries a firm invoices from
     */
    public function __construct(
        private TimeQueries $time,
        private ProjectDirectory $work,
        private RateResolver $rates,
        private InstanceFirm $firm,
        private OwnerCheck $owner,
        private TimeSelections $selections,
        #[AutowireIterator(InvoicingCountry::TAG)]
        private iterable $countries,
    ) {
    }

    /**
     * Every project, archived ones included, by name: their time may still be due.
     *
     * @return list<ProjectSummary>
     *
     * @throws TimeInvoicingRefused for anyone but an owner
     */
    public function projects(): array
    {
        $this->checkOwner();
        $projects = [...$this->work->all(), ...$this->work->all(true)];
        usort($projects, static fn (ProjectSummary $a, ProjectSummary $b): int => strnatcasecmp($a->name, $b->name));

        return $projects;
    }

    /**
     * The time in scope that may go on the invoice, oldest first.
     *
     * @return list<TimeCandidate>
     *
     * @throws TimeInvoicingRefused for anyone but an owner
     */
    public function candidates(TimeScope $scope): array
    {
        $this->checkOwner();
        if ([] === $scope->projectIds) {
            return [];
        }
        $projects = array_flip($scope->projectIds);
        $rates = [];
        $candidates = [];
        foreach ($this->time->reportEntries(new TimeReportFilter($scope->from, $scope->until, clientId: $scope->clientId, billable: true, invoiced: false)) as $entry) {
            // A timer that still runs has no minutes yet.
            if (!isset($projects[$entry->projectId]) || null === $entry->minutes) {
                continue;
            }
            $pair = "{$entry->projectId}/{$entry->membershipId}";
            if (!\array_key_exists($pair, $rates)) {
                $rates[$pair] = $this->rates->resolve($entry->projectId, $entry->membershipId);
            }
            $candidates[] = new TimeCandidate($entry, $rates[$pair]?->rate, $rates[$pair]?->source);
        }

        return $candidates;
    }

    /**
     * The lines the ticked entries in scope make. An entry no longer in scope,
     * invoiced or changed meanwhile is not among them.
     *
     * @param list<string> $entryIds
     *
     * @return list<TimeLine>
     *
     * @throws TimeInvoicingRefused when nothing is ticked, an entry has no rate, or the rates are not all in the currency the firm invoices in
     */
    public function lines(TimeScope $scope, array $entryIds, LineGrouping $grouping, TimeRounding $rounding): array
    {
        $ticked = array_flip($entryIds);
        $times = [];
        $missing = [];
        foreach ($this->candidates($scope) as $candidate) {
            if (!isset($ticked[$candidate->entry->id])) {
                continue;
            }
            $entry = $candidate->entry;
            if (!$candidate->rate instanceof Money) {
                $missing[] = $entry;
                continue;
            }
            $times[] = $this->billable($entry, $candidate->rate);
        }
        if ([] !== $missing) {
            throw new TimeInvoicingRefused('rate_missing', ['project_ids' => $this->distinct($missing, static fn (TimeEntryRow $entry): string => $entry->projectId), 'person_ids' => $this->distinct($missing, static fn (TimeEntryRow $entry): string => $entry->membershipId), 'missing' => $this->distinct($missing, static fn (TimeEntryRow $entry): string => $entry->projectName.' / '.$entry->personName)]);
        }
        if ([] === $times) {
            throw new TimeInvoicingRefused('nothing');
        }
        if (\count(array_unique(array_map(static fn (BillableTime $time): string => $time->rate->currency()->code(), $times))) > 1) {
            throw new TimeInvoicingRefused('currencies');
        }
        if ($times[0]->rate->currency() !== $this->currencyOf()) {
            throw new TimeInvoicingRefused('firm_currency');
        }
        $lines = TimeLines::of($times, $grouping, $rounding);
        if (\count($lines) > BilledWorkDraft::MAX_LINES) {
            throw new TimeInvoicingRefused('too_many_lines');
        }

        return $lines;
    }

    /**
     * Keeps the lines for the invoice form to open with and to issue.
     *
     * @param list<TimeLine> $lines from lines()
     * @param string         $unit  the unit of an hour on the invoice
     * @param string         $date  the format of a day in a line's text
     *
     * @return string the reference the form carries
     *
     * @throws TimeInvoicingRefused for anyone but an owner
     */
    public function select(TimeScope $scope, array $lines, string $unit, string $date): string
    {
        return $this->selections->save($this->selection($scope, $lines, $unit, $date));
    }

    /**
     * The lines as an invoice bills them, kept nowhere: what select() keeps,
     * and what the API issues at once.
     *
     * @param list<TimeLine> $lines from lines()
     *
     * @throws TimeInvoicingRefused for anyone but an owner, or without lines
     */
    public function selection(TimeScope $scope, array $lines, string $unit, string $date): TimeSelection
    {
        $this->checkOwner();
        if ([] === $lines) {
            throw new TimeInvoicingRefused('nothing');
        }
        $selected = array_map(static fn (TimeLine $line): SelectedLine => new SelectedLine(
            $line->key,
            $line->text($date),
            $line->hours(),
            $unit,
            $line->rate,
            array_map(static fn (BilledTime $billed): SelectedEntry => new SelectedEntry($billed->time->entryId, $billed->time->fingerprint, $billed->minutes), $line->entries),
        ), $lines);

        return new TimeSelection($scope->clientId, $lines[0]->rate->currency(), $selected);
    }

    /**
     * The timers in scope that still run: their time is not invoiced until they stop.
     *
     * @return list<string> their entry ids
     *
     * @throws TimeInvoicingRefused for anyone but an owner
     */
    public function running(TimeScope $scope): array
    {
        $this->checkOwner();
        $projects = array_flip($scope->projectIds);
        $running = [];
        foreach ($this->time->runningEntries(new TimeReportFilter($scope->from, $scope->until, clientId: $scope->clientId, billable: true, invoiced: false)) as $entry) {
            if (isset($projects[$entry->projectId])) {
                $running[] = $entry->id;
            }
        }

        return $running;
    }

    /**
     * The currency the firm invoices in.
     *
     * @throws TimeInvoicingRefused for a firm whose country has no invoicing rules
     */
    private function currencyOf(): Currency
    {
        $code = $this->firm->get()->address()->countryCode;
        foreach ($this->countries as $country) {
            if ($country->supports($code)) {
                return $country->homeCurrency();
            }
        }

        throw new TimeInvoicingRefused('country');
    }

    private function billable(TimeEntryRow $entry, Money $rate): BillableTime
    {
        return new BillableTime($entry->id, $entry->projectId, $entry->projectName, $entry->taskId, $entry->taskTitle, $entry->membershipId, $entry->personName, $entry->workedOn, (int) $entry->minutes, $entry->note, $rate, EntryFingerprint::ofRow($entry));
    }

    /**
     * @throws TimeInvoicingRefused
     */
    private function checkOwner(): void
    {
        if (!$this->owner->isOwner()) {
            throw new TimeInvoicingRefused('not_allowed');
        }
    }

    /**
     * @param list<TimeEntryRow>             $entries
     * @param \Closure(TimeEntryRow): string $of
     *
     * @return list<string> each value once
     */
    private function distinct(array $entries, \Closure $of): array
    {
        return array_values(array_unique(array_map($of, $entries)));
    }
}
