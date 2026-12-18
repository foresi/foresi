<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\CashFlow\Infrastructure\Api;

use Foresi\CashFlow\Application\AccountOpening;
use Foresi\CashFlow\Application\Forecast;
use Foresi\CashFlow\Application\ForecastLine;
use Foresi\CashFlow\Application\HiddenTotal;
use Foresi\CashFlow\Application\PeriodForecast;
use Foresi\CashFlow\Application\ScenarioSeries;
use Foresi\CashFlow\Application\UndatedLine;
use Foresi\CashFlow\Contract\FlowCertainty;
use Foresi\CashFlow\Contract\FlowFlag;
use Foresi\CashFlow\Contract\PlannedInvoice;
use Foresi\CashFlow\Contract\UnbilledTimeDefault;
use Foresi\CashFlow\Domain\Checkpoint;
use Foresi\CashFlow\Domain\DocumentPairing;
use Foresi\CashFlow\Domain\ExpectedDate;
use Foresi\CashFlow\Domain\PairingCandidate;
use Foresi\CashFlow\Domain\PlannedItem;
use Foresi\CashFlow\Domain\PlannedItemVat;
use Foresi\CashFlow\Domain\Scenario;
use Foresi\Party\Domain\LegalEntity;
use Foresi\Shared\Domain\Currency;
use Foresi\Shared\Domain\Money;
use Foresi\Shared\Infrastructure\Api\JsonValues;

/**
 * The cash flow as the REST API and MCP write it (snake case, money in minor
 * units with its currency, days in ISO 8601).
 */
final class CashFlowJson
{
    /**
     * A planned item with the net and the VAT of one occurrence as stated,
     * both null when no VAT is stated; vat_missing while the firm is a VAT
     * payer and the item states none (PlannedItemVatRule).
     *
     * @return array<string, mixed>
     */
    public static function plannedItem(PlannedItem $item, \DateTimeZone $zone, LegalEntity $firm, bool $vatMissing = false): array
    {
        $recurrence = $item->recurrence($zone);
        $match = $item->matchRule();
        $tolerance = $match->toleranceMinor();
        $counterparty = $item->counterparty();
        $vat = $item->vat();

        return [
            'id' => $item->id(),
            'firm' => ['id' => $firm->id(), 'name' => $firm->name()],
            'direction' => $item->direction()->value,
            'name' => $item->name(),
            'category' => $item->category()->value,
            'amount' => JsonValues::money($item->amount()),
            'vat_mode' => $item->vatMode()->value,
            'vat_rate' => $item->vatRate(),
            'net' => $vat instanceof PlannedItemVat ? JsonValues::money($vat->net) : null,
            'vat' => $vat instanceof PlannedItemVat ? JsonValues::money($vat->vat) : null,
            'vat_missing' => $vatMissing,
            'counterparty' => $counterparty instanceof \Foresi\Party\Domain\Party ? ['id' => $counterparty->id(), 'name' => $counterparty->displayName()] : null,
            'on' => JsonValues::date($item->firstOn()),
            'repeat' => $recurrence?->unit()->value,
            'every' => $recurrence?->every(),
            'last_day_of_month' => $recurrence?->onLastDayOfMonth() ?? false,
            'ends_on' => JsonValues::date($recurrence?->endOn()),
            'ends_after' => $recurrence?->endAfter(),
            'included' => $item->isIncluded(),
            'skipped_on' => $item->skippedOn(),
            'scenario_ids' => $item->scenarioIds(),
            'match' => [
                'account' => $match->counterpartyAccount(),
                'variable_symbol' => $match->variableSymbol(),
                'tolerance' => null === $tolerance ? null : JsonValues::money(Money::ofMinor($tolerance, $item->amount()->currency())),
            ],
            'created_at' => JsonValues::timestamp($item->createdAt()),
        ];
    }

    /**
     * A document's pairing with a planned occurrence: its subject, state, the item and the occurrence day it is
     * paired with (null for a proposal with several candidates and for a declined one), every candidate with the
     * item's name, and when a person decided it.
     *
     * @param array<string, string> $names the names of the planned items, by id
     *
     * @return array<string, mixed>
     */
    public static function pairing(DocumentPairing $pairing, array $names, ?string $url): array
    {
        $itemId = $pairing->plannedItemId();

        return [
            'subject' => ['type' => $pairing->subjectType(), 'id' => $pairing->subjectId(), 'url' => $url],
            'state' => $pairing->state()->value,
            'counterparty_id' => $pairing->counterpartyId(),
            'planned_item_id' => $itemId,
            'planned_item_name' => null === $itemId ? null : ($names[$itemId] ?? null),
            'occurrence_on' => JsonValues::date($pairing->occurrenceOn()),
            'candidates' => array_map(static fn (PairingCandidate $candidate): array => [
                'planned_item_id' => $candidate->plannedItemId,
                'planned_item_name' => $names[$candidate->plannedItemId] ?? null,
                'occurrence_on' => JsonValues::date($candidate->occurrenceOn),
            ], $pairing->candidates()),
            'decided_by' => $pairing->decidedBy(),
            'decided_at' => JsonValues::timestamp($pairing->decidedAt()),
            'created_at' => JsonValues::timestamp($pairing->createdAt()),
            'updated_at' => JsonValues::timestamp($pairing->updatedAt()),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public static function checkpoint(Checkpoint $checkpoint, LegalEntity $firm): array
    {
        $account = $checkpoint->account();

        return [
            'id' => $checkpoint->id(),
            'bank_account' => ['id' => $account->id(), 'iban' => $account->iban(), 'label' => $account->label()],
            'firm_id' => $firm->id(),
            'on' => JsonValues::date($checkpoint->on()),
            'amount' => JsonValues::money($checkpoint->amount()),
            'recorded_at' => JsonValues::timestamp($checkpoint->recordedAt()),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public static function expectedDate(string $type, string $id, ?ExpectedDate $expected): array
    {
        return ['subject_type' => $type, 'subject_id' => $id, 'expected_on' => JsonValues::date($expected?->expectedOn())];
    }

    /**
     * @return array<string, mixed>
     */
    public static function settings(string $firmId, UnbilledTimeDefault $unbilledTimeDefault): array
    {
        return ['firm_id' => $firmId, 'unbilled_time_default' => $unbilledTimeDefault->value];
    }

    /**
     * @return array<string, mixed>
     */
    public static function minimumBalance(string $firmId, ?Money $amount): array
    {
        return ['firm_id' => $firmId, 'amount' => $amount instanceof Money ? JsonValues::money($amount) : null];
    }

    /**
     * @return array<string, mixed>
     */
    public static function forecast(Forecast $forecast, LegalEntity $firm): array
    {
        $periods = $forecast->periods;

        return [
            'firm' => ['id' => $firm->id(), 'name' => $firm->name()],
            'currency' => Currency::of('CZK')->code(),
            'today' => JsonValues::date($forecast->today),
            'from' => JsonValues::date($forecast->from),
            // The certainties counted: every one unless a filter chose some.
            'certainty' => null === $forecast->certainties ? FlowCertainty::values() : array_map(static fn (FlowCertainty $certainty): string => $certainty->value, $forecast->certainties),
            'to' => JsonValues::date([] === $periods ? null : $periods[array_key_last($periods)]->period->end),
            'balance' => [
                'amount' => JsonValues::money($forecast->opening),
                'as_of' => JsonValues::date($forecast->balanceAsOf),
                'stale' => $forecast->stale,
                'accounts' => array_map(self::account(...), $forecast->accounts),
            ],
            'periods' => array_map(self::period(...), $periods),
            // What is expected without a day: in no period and in no balance.
            'undated' => [
                'inflows' => self::totals($forecast->undated->inflows, $forecast->undated->inflowsByCertainty),
                'outflows' => self::totals($forecast->undated->outflows, $forecast->undated->outflowsByCertainty),
                'items' => array_map(self::undatedLine(...), $forecast->undated->lines),
                'hidden_items' => array_map(self::hidden(...), $forecast->undated->hidden),
            ],
            'lowest' => ['amount' => JsonValues::money($forecast->lowest), 'on' => JsonValues::date($forecast->lowestOn)],
            'minimum_balance' => $forecast->minimum instanceof Money ? JsonValues::money($forecast->minimum) : null,
            'unbilled_time_default' => $forecast->unbilledTimeDefault->value,
            'shortfall_on' => JsonValues::date($forecast->shortfallOn),
            'incomplete' => $forecast->isIncomplete(),
            'unavailable_sources' => $forecast->unavailableSources,
            'unavailable_rates' => $forecast->unavailableRates,
            'restricted_sources' => $forecast->restrictedSources,
            // The scenario whose planned items count, and the others asked for next to it (ADR 0055).
            'scenario_id' => $forecast->scenarioId,
            'comparisons' => array_map(static fn (ScenarioSeries $series): array => [
                'scenario_id' => $series->scenarioId,
                'closings' => array_map(JsonValues::money(...), $series->closings),
                'lowest' => ['amount' => JsonValues::money($series->lowest), 'on' => JsonValues::date($series->lowestOn)],
                'shortfall_on' => JsonValues::date($series->shortfallOn),
                'end' => JsonValues::money($series->end),
            ], $forecast->comparisons),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public static function scenario(Scenario $scenario, string $name, int $items): array
    {
        return [
            'id' => $scenario->id(),
            'name' => $name,
            'main' => $scenario->isMain(),
            'position' => $scenario->position(),
            'planned_items' => $items,
            'created_at' => JsonValues::timestamp($scenario->createdAt()),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private static function account(AccountOpening $opening): array
    {
        return [
            'id' => $opening->account->id(),
            'iban' => $opening->account->iban(),
            'label' => $opening->account->label(),
            'balance' => $opening->balance instanceof Money ? JsonValues::money($opening->balance) : null,
            'amount' => $opening->amount instanceof Money ? JsonValues::money($opening->amount) : null,
            'as_of' => JsonValues::date($opening->asOf),
            'source' => $opening->source,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private static function period(PeriodForecast $period): array
    {
        return [
            'key' => $period->period->key(),
            'kind' => $period->period->kind->value,
            'start' => JsonValues::date($period->period->start),
            'end' => JsonValues::date($period->period->end),
            'opening' => JsonValues::money($period->opening),
            'inflows' => self::totals($period->inflows, $period->inflowsByCertainty),
            'outflows' => self::totals($period->outflows, $period->outflowsByCertainty),
            'closing' => JsonValues::money($period->closing),
            'items' => array_map(self::line(...), $period->lines),
            'hidden_items' => array_map(self::hidden(...), $period->hidden),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private static function hidden(HiddenTotal $hidden): array
    {
        return [
            'source' => $hidden->source,
            'direction' => $hidden->direction->value,
            'category' => $hidden->category->value,
            'amount_czk' => JsonValues::money($hidden->amount),
            'count' => $hidden->count,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private static function undatedLine(UndatedLine $line): array
    {
        $flow = $line->flow;

        return [
            'source' => $flow->source,
            'subject' => ['type' => $flow->subject->type, 'id' => $flow->subject->id, 'url' => $flow->subject->url],
            'direction' => $flow->direction->value,
            'label' => $flow->label,
            'category' => $flow->category->value,
            'certainty' => $flow->certainty->value,
            'amount' => JsonValues::money($flow->amount),
            'amount_czk' => JsonValues::money($line->amount),
            'counterparty_id' => $flow->counterpartyId,
            ...self::plannedInvoice($flow->plannedInvoice),
        ];
    }

    /**
     * The invoice a flow waits for, on the flows that wait for one, such as of unbilled time: its day and
     * where the day comes from (project, default or none).
     *
     * @return array<string, mixed>
     */
    private static function plannedInvoice(?PlannedInvoice $invoice): array
    {
        return $invoice instanceof PlannedInvoice ? ['planned_invoice_on' => JsonValues::date($invoice->on), 'planned_invoice_on_source' => $invoice->source->value] : [];
    }

    /**
     * @param array<string, Money> $byCategory
     * @param array<string, Money> $byCertainty
     *
     * @return array<string, mixed>
     */
    private static function totals(array $byCategory, array $byCertainty): array
    {
        $total = Money::ofMinor(0, Currency::of('CZK'));
        foreach ($byCategory as $amount) {
            $total = $total->plus($amount);
        }
        ksort($byCategory);
        // In the order of FlowCertainty, from a document to an estimate.
        $certainties = [];
        foreach (FlowCertainty::values() as $certainty) {
            if (isset($byCertainty[$certainty])) {
                $certainties[$certainty] = JsonValues::money($byCertainty[$certainty]);
            }
        }

        // An empty object, not an empty list, when nothing flows.
        return [
            'total' => JsonValues::money($total),
            'by_category' => [] === $byCategory ? new \stdClass() : array_map(JsonValues::money(...), $byCategory),
            'by_certainty' => [] === $certainties ? new \stdClass() : $certainties,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private static function line(ForecastLine $line): array
    {
        $flow = $line->flow;

        return [
            'source' => $flow->source,
            'subject' => ['type' => $flow->subject->type, 'id' => $flow->subject->id, 'url' => $flow->subject->url],
            'direction' => $flow->direction->value,
            'label' => $flow->label,
            'category' => $flow->category->value,
            'certainty' => $flow->certainty->value,
            'flags' => array_map(static fn (FlowFlag $flag): string => $flag->value, $flow->flags),
            'expected_on' => JsonValues::date($flow->expectedOn),
            'counted_on' => JsonValues::date($line->countedOn),
            'amount' => JsonValues::money($flow->amount),
            'amount_czk' => JsonValues::money($line->amount),
            'counterparty_id' => $flow->counterpartyId,
            ...self::plannedInvoice($flow->plannedInvoice),
        ];
    }
}
