<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Timesheet\Integration\CashFlow;

use Foresi\CashFlow\Contract\CashFlowSettings;
use Foresi\CashFlow\Contract\ExpectedFlow;
use Foresi\CashFlow\Contract\FlowCategory;
use Foresi\CashFlow\Contract\FlowCertainty;
use Foresi\CashFlow\Contract\FlowDirection;
use Foresi\CashFlow\Contract\FlowSubject;
use Foresi\CashFlow\Contract\PlannedInvoice;
use Foresi\CashFlow\Contract\PlannedInvoiceSource;
use Foresi\CashFlow\Contract\UndatedFlow;
use Foresi\CashFlow\Contract\UndatedFlowSource;
use Foresi\Identity\Application\ApiTokenContext;
use Foresi\Identity\Application\ApiTokenGrant;
use Foresi\Identity\Application\OwnerCheck;
use Foresi\Identity\Domain\ApiScope;
use Foresi\Party\Contract\PartyDirectory;
use Foresi\Party\Contract\PartySummary;
use Foresi\Timesheet\Application\ProjectTimeSettingStore;
use Foresi\Timesheet\Application\TimeReportFilter;
use Foresi\Timesheet\Application\UnbilledTime;
use Foresi\Timesheet\Application\UnbilledValue;
use Foresi\Timesheet\Application\ValuedTime;
use Symfony\Component\Routing\Exception\RouteNotFoundException;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

/**
 * Billable time logged and not invoiced yet, as money the firm will invoice
 * (ADR 0057): a flow per project, invoicing day and currency, its value at the
 * rates invoicing would take now, money in, revenue, certainty work, the
 * client as the counterparty. It comes in the client's due days (14 for a
 * client the caller does not see) after the day the time is to be invoiced,
 * as a planned invoice of a deal does:
 *
 * - the day set on the project (UnbilledTimeDates) comes first;
 * - once that day has passed, the time logged until it is late: counted in
 *   the first period as overdue, dated on that day; the time logged after it
 *   waits for the next invoice, as without a day;
 * - without a day, the firm's rule (UnbilledTimeDefault): the last day of the
 *   month, or none, when the time stays undated and in no balance (D1).
 *
 * Each flow names its planned invoice: the day and where it comes from. Once
 * invoiced, the entries leave this source and the invoice is counted as a
 * document, so nothing is counted twice.
 *
 * The amounts tell the rates, which only an owner sees: anyone else, and a
 * token without hourly_rates:read, reads the total of the source only.
 */
final readonly class UnbilledTimeFlows implements UndatedFlowSource
{
    public const string KEY = 'timesheet.unbilled_time';
    public const string SUBJECT = 'project_unbilled_time';
    /** The REST read of the unbilled time, which the billing of time gives when Invoicing is installed. */
    private const string API_ROUTE = 'api_v1_time_entries_unbilled';
    /** The due days of a client the caller does not see, as Invoicing's default. */
    private const int DUE_DAYS = 14;

    public function __construct(
        private UnbilledTime $unbilled,
        private ProjectTimeSettingStore $settings,
        private CashFlowSettings $cashFlow,
        private PartyDirectory $parties,
        private OwnerCheck $owner,
        private ApiTokenContext $tokens,
        private UrlGeneratorInterface $urls,
    ) {
    }

    public function key(): string
    {
        return self::KEY;
    }

    public function mayReadDetails(): bool
    {
        $grant = $this->tokens->grant();

        return $this->owner->isOwner() && (!$grant instanceof ApiTokenGrant || $grant->allows(ApiScope::of('hourly_rates', false)));
    }

    /**
     * The time with an invoicing day: its money on the day and the client's due days after.
     */
    public function flows(\DateTimeImmutable $from, \DateTimeImmutable $to, \DateTimeImmutable $today): iterable
    {
        $last = $to->format('Y-m-d');
        foreach ($this->parts($today) as $part) {
            $invoiceOn = $part->invoice->on;
            if (!$invoiceOn instanceof \DateTimeImmutable) {
                continue;
            }
            // Late: on the missed day, which the forecast counts first as overdue.
            $on = $part->late ? $invoiceOn : $invoiceOn->modify(\sprintf('+%d days', $part->dueDays));
            if ($on->format('Y-m-d') > $last) {
                continue;
            }
            foreach ($part->value->amounts as $amount) {
                if (!$amount->isZero()) {
                    yield new ExpectedFlow(self::KEY, $this->subject($part), FlowDirection::In, $amount, $on, FlowCategory::Revenue, FlowCertainty::Work, $part->projectName, counterpartyId: $part->clientId, plannedInvoice: $part->invoice);
                }
            }
        }
    }

    /**
     * The time nothing gives an invoicing day.
     */
    public function undatedFlows(\DateTimeImmutable $today): iterable
    {
        foreach ($this->parts($today) as $part) {
            if ($part->invoice->on instanceof \DateTimeImmutable) {
                continue;
            }
            foreach ($part->value->amounts as $amount) {
                if (!$amount->isZero()) {
                    yield new UndatedFlow(self::KEY, $this->subject($part), FlowDirection::In, $amount, FlowCategory::Revenue, FlowCertainty::Work, $part->projectName, $part->clientId, $part->invoice);
                }
            }
        }
    }

    /**
     * The unbilled time split by the day it is to be invoiced, in the order of the projects' names.
     *
     * @return list<UnbilledTimePart>
     */
    private function parts(\DateTimeImmutable $today): array
    {
        $set = $this->settings->unbilledExpectedDates();
        $default = $this->cashFlow->unbilledTimeDefault()->invoiceDay($today);
        $default = $default instanceof \DateTimeImmutable ? new \DateTimeImmutable($default->format('Y-m-d'), $today->getTimezone()) : null;
        /** @var array<string, array<string, array{PlannedInvoice, bool, list<ValuedTime>}>> $groups by project, then by invoice */
        $groups = [];
        foreach ($this->unbilled->entries(new TimeReportFilter(null, null)) as $time) {
            $projectId = $time->entry->projectId;
            [$invoice, $late] = $this->invoiceOf($set[$projectId] ?? null, $time, $default, $today);
            $group = $invoice->source->value.':'.$invoice->on?->format('Y-m-d');
            $groups[$projectId][$group] ??= [$invoice, $late, []];
            $groups[$projectId][$group][2][] = $time;
        }
        $parts = [];
        $dueDays = [];
        foreach ($groups as $projectId => $invoices) {
            foreach ($invoices as [$invoice, $late, $times]) {
                $first = $times[0]->entry;
                $client = $first->clientId;
                if (null !== $client && !isset($dueDays[$client])) {
                    $party = $this->parties->find($client);
                    $dueDays[$client] = $party instanceof PartySummary ? $party->dueDays : self::DUE_DAYS;
                }
                $parts[] = new UnbilledTimePart($projectId, $first->projectName, $client, UnbilledValue::of($times), $invoice, $late, null === $client ? self::DUE_DAYS : $dueDays[$client]);
            }
        }
        usort($parts, static function (UnbilledTimePart $a, UnbilledTimePart $b): int {
            $byName = strnatcasecmp($a->projectName, $b->projectName);

            return 0 === $byName ? strcmp($a->projectId, $b->projectId) : $byName;
        });

        return $parts;
    }

    /**
     * The invoice an entry waits for, and whether its day has passed.
     *
     * @return array{PlannedInvoice, bool}
     */
    private function invoiceOf(?\DateTimeImmutable $set, ValuedTime $time, ?\DateTimeImmutable $default, \DateTimeImmutable $today): array
    {
        if ($set instanceof \DateTimeImmutable) {
            $day = $set->format('Y-m-d');
            $on = new \DateTimeImmutable($day, $today->getTimezone());
            if ($day >= $today->format('Y-m-d')) {
                return [new PlannedInvoice($on, PlannedInvoiceSource::Project), false];
            }
            // The day has passed: the time logged until it is late; the time after it waits for the next invoice.
            if ($time->entry->workedOn->format('Y-m-d') <= $day) {
                return [new PlannedInvoice($on, PlannedInvoiceSource::Project), true];
            }
        }

        return [$default instanceof \DateTimeImmutable ? new PlannedInvoice($default, PlannedInvoiceSource::Default) : new PlannedInvoice(null, PlannedInvoiceSource::None), false];
    }

    private function subject(UnbilledTimePart $part): FlowSubject
    {
        return new FlowSubject(self::SUBJECT, $part->projectId, $this->url($part->projectId), $part->projectName);
    }

    private function url(string $projectId): ?string
    {
        try {
            return $this->urls->generate(self::API_ROUTE, ['project_id' => $projectId], UrlGeneratorInterface::ABSOLUTE_PATH);
        } catch (RouteNotFoundException) {
            return null;
        }
    }
}
