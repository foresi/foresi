<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Deals\Infrastructure\Api;

use Foresi\Deals\Application\BillingEntryView;
use Foresi\Deals\Application\DealDetail;
use Foresi\Deals\Application\DealLinkView;
use Foresi\Deals\Application\DealTags;
use Foresi\Deals\Application\HourlyValue;
use Foresi\Deals\Application\LineProjects;
use Foresi\Deals\Application\LostReasonNames;
use Foresi\Deals\Application\SalesStore;
use Foresi\Deals\Application\StageNames;
use Foresi\Deals\Contract\BillingDocumentType;
use Foresi\Deals\Contract\Field\DealExtension;
use Foresi\Deals\Domain\Deal;
use Foresi\Deals\Domain\DealLine;
use Foresi\Deals\Domain\LostReason;
use Foresi\Deals\Domain\Stage;
use Foresi\Party\Contract\PartyDirectory;
use Foresi\Party\Contract\PartyPersonSummary;
use Foresi\Shared\Application\Field\CustomFieldPayload;
use Foresi\Shared\Domain\Money;
use Foresi\Shared\Infrastructure\Api\JsonValues;

/**
 * Deals, stages and lost reasons as REST and MCP write them (schemas
 * SalesDeal, SalesDealSummary, SalesStage and SalesLostReason). A deal carries
 * its custom fields and its tags (spec 36.18), each {id, name, colour}, none where
 * the Tags module is not installed; the tags of a list are read in one go.
 */
final readonly class SalesJson
{
    public function __construct(
        private SalesStore $store,
        private PartyDirectory $parties,
        private StageNames $stageNames,
        private LostReasonNames $reasonNames,
        private LineProjects $projects,
        private CustomFieldPayload $customFields,
        private ?DealTags $tags = null,
    ) {
    }

    /**
     * One deal with its lines, value, links, contact persons and billing plan.
     *
     * @return array<string, mixed>
     */
    public function deal(DealDetail $detail): array
    {
        $deal = $detail->deal;

        return $this->customFields->attachOne(DealExtension::RECORD, [
            'id' => $deal->id(),
            'title' => $deal->title(),
            'description' => $deal->description(),
            'status' => $deal->status()->value,
            'client' => $this->client($deal),
            'owner_user_id' => $deal->ownerUserId(),
            'stage' => $this->stageReference($detail->stage),
            'won_at' => JsonValues::timestamp($deal->wonAt()),
            'lost_at' => JsonValues::timestamp($deal->lostAt()),
            'lost_reason' => $this->reasonReference($detail->lostReason),
            'lost_note' => $deal->lostNote(),
            'contacts' => array_map(static fn (PartyPersonSummary $person): array => ['id' => $person->id, 'name' => $person->displayName], $detail->contactPersons),
            'lines' => array_map($this->line(...), $detail->lines),
            'value' => [
                'one_off' => array_values(array_map(JsonValues::money(...), $detail->value->oneOff)),
                'monthly' => array_values(array_map(JsonValues::money(...), $detail->value->monthly)),
                'approximate' => $detail->value->approximate,
                'hourly' => array_map(static fn (HourlyValue $line): array => [
                    'rate' => JsonValues::money($line->rate),
                    'expected_hours' => $line->expectedHours,
                    'expected_amount' => $line->expectedAmount instanceof Money ? JsonValues::money($line->expectedAmount) : null,
                ], array_merge(...array_values($detail->value->hourly))),
            ],
            'links' => array_map(static fn (DealLinkView $view): array => [
                'id' => $view->link->id(),
                'type' => $view->link->type()->value,
                'direction' => $view->outgoing ? 'outgoing' : 'incoming',
                'deal' => ['id' => $view->other->id(), 'title' => $view->other->title(), 'status' => $view->other->status()->value],
            ], $detail->links),
            'billing_plan' => [
                'entries' => array_map($this->billingEntry(...), $detail->billingPlan->entries),
                'not_planned' => array_values(array_map(JsonValues::money(...), $detail->billingPlan->notPlanned)),
                'not_invoiced' => array_values(array_map(JsonValues::money(...), $detail->billingPlan->notInvoiced())),
            ],
            'tags' => $this->tags?->of([$deal->id()])[$deal->id()] ?? [],
            'trashed' => $deal->isTrashed(),
            'trashed_at' => JsonValues::timestamp($deal->trashedAt()),
            'created_at' => JsonValues::timestamp($deal->createdAt()),
            'updated_at' => JsonValues::timestamp($deal->updatedAt()),
        ]);
    }

    /**
     * One planned invoice of the billing plan.
     *
     * @return array<string, mixed>
     */
    private function billingEntry(BillingEntryView $view): array
    {
        $entry = $view->entry;
        $document = $view->document;
        $type = $entry->fulfilledType();

        return [
            'id' => $entry->id(),
            'kind' => $entry->kind()->value,
            'line_id' => $entry->lineId(),
            'amount' => $view->amount instanceof Money ? JsonValues::money($view->amount) : null,
            'expected_on' => JsonValues::date($entry->expectedOn()),
            'text' => $entry->text(),
            'state' => $view->state,
            'fulfilled_by' => $type instanceof BillingDocumentType ? [
                'type' => $type->value,
                'id' => $entry->fulfilledId(),
                'label' => $document?->label,
            ] : null,
            'created_at' => JsonValues::timestamp($entry->createdAt()),
            'updated_at' => JsonValues::timestamp($entry->updatedAt()),
        ];
    }

    /**
     * Deals as a list shows them, without their lines, links and contact persons.
     *
     * @param list<Deal> $deals
     *
     * @return list<array<string, mixed>>
     */
    public function summaries(array $deals): array
    {
        $stages = [];
        foreach ($this->store->stages(true) as $stage) {
            $stages[$stage->id()] = $stage;
        }
        $reasons = [];
        foreach ($this->store->lostReasons(true) as $reason) {
            $reasons[$reason->id()] = $reason;
        }
        $clients = [];
        $ids = array_map(static fn (Deal $deal): string => $deal->id(), $deals);
        $tags = !$this->tags instanceof DealTags || [] === $ids ? [] : $this->tags->of($ids);

        return $this->customFields->attach(DealExtension::RECORD, array_map(function (Deal $deal) use ($stages, $reasons, $tags, &$clients): array {
            $reasonId = $deal->lostReasonId();

            return [
                'id' => $deal->id(),
                'title' => $deal->title(),
                'status' => $deal->status()->value,
                'client' => $clients[$deal->clientPartyId()] ??= $this->client($deal),
                'owner_user_id' => $deal->ownerUserId(),
                'stage' => $this->stageReference($stages[$deal->stageId()] ?? null),
                'won_at' => JsonValues::timestamp($deal->wonAt()),
                'lost_at' => JsonValues::timestamp($deal->lostAt()),
                'lost_reason' => $this->reasonReference(null === $reasonId ? null : $reasons[$reasonId] ?? null),
                'tags' => $tags[$deal->id()] ?? [],
                'created_at' => JsonValues::timestamp($deal->createdAt()),
                'updated_at' => JsonValues::timestamp($deal->updatedAt()),
            ];
        }, $deals));
    }

    /**
     * @return array<string, mixed>
     */
    public function line(DealLine $line): array
    {
        $price = $line->unitPrice();

        return [
            'id' => $line->id(),
            'position' => $line->position(),
            'product_id' => $line->productId(),
            'name' => $line->name(),
            'unit' => $line->unit(),
            'quantity' => $line->quantity(),
            'unit_price' => $price instanceof Money ? JsonValues::money($price) : null,
            'billing_kind' => $line->billingKind()->value,
            'recurrence_unit' => $line->recurrenceUnit()?->value,
            'interval' => $line->interval(),
            'cycles' => $line->cycles(),
            ...$this->project($line),
        ];
    }

    /**
     * The project of an hourly line and the billable time logged on it.
     *
     * @return array{project: array{id: string, name: ?string}|null, logged_billable_minutes: ?int}
     */
    private function project(DealLine $line): array
    {
        $id = $line->projectId();
        if (null === $id) {
            return ['project' => null, 'logged_billable_minutes' => null];
        }

        return ['project' => ['id' => $id, 'name' => $this->projects->find($id)?->name], 'logged_billable_minutes' => $this->projects->billableMinutes($id)];
    }

    /**
     * @return array<string, mixed>
     */
    public function stage(Stage $stage): array
    {
        return [
            'id' => $stage->id(),
            'key' => $stage->key(),
            'name' => $this->stageNames->of($stage),
            'position' => $stage->position(),
            'archived' => $stage->isArchived(),
            'archived_at' => JsonValues::timestamp($stage->archivedAt()),
            'created_at' => JsonValues::timestamp($stage->createdAt()),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function lostReason(LostReason $reason): array
    {
        return [
            'id' => $reason->id(),
            'key' => $reason->key(),
            'name' => $this->reasonNames->of($reason),
            'position' => $reason->position(),
            'archived' => $reason->isArchived(),
            'archived_at' => JsonValues::timestamp($reason->archivedAt()),
            'created_at' => JsonValues::timestamp($reason->createdAt()),
        ];
    }

    /**
     * @return array{id: string, name: string}
     */
    private function client(Deal $deal): array
    {
        return ['id' => $deal->clientPartyId(), 'name' => $this->parties->find($deal->clientPartyId())->displayName ?? ''];
    }

    /**
     * @return array{id: string, key: string|null, name: string}|null
     */
    private function stageReference(?Stage $stage): ?array
    {
        return $stage instanceof Stage ? ['id' => $stage->id(), 'key' => $stage->key(), 'name' => $this->stageNames->of($stage)] : null;
    }

    /**
     * @return array{id: string, key: string|null, name: string}|null
     */
    private function reasonReference(?LostReason $reason): ?array
    {
        return $reason instanceof LostReason ? ['id' => $reason->id(), 'key' => $reason->key(), 'name' => $this->reasonNames->of($reason)] : null;
    }
}
