<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Deals\Application;

use Foresi\Deals\Domain\Deal;
use Foresi\Deals\Domain\DealContact;
use Foresi\Deals\Domain\DealStatus;
use Foresi\Deals\Domain\LostReason;
use Foresi\Deals\Domain\Stage;
use Foresi\Party\Contract\PartyDirectory;
use Foresi\Party\Contract\PartyPersonSummary;

/**
 * What the screens, the API and MCP read of Sales, for the owners and members
 * of the organisation only. A list leaves out the deals in the trash; one deal
 * read by its id is shown from the trash too, so it can be restored.
 */
final readonly class DealReads
{
    /** The longest text a search looks for; a longer one is cut. */
    public const int MAX_TEXT = 100;

    public function __construct(
        private SalesAccess $access,
        private SalesStore $store,
        private PartyDirectory $parties,
        private BillingPlans $billingPlans,
        private ?DealTags $tags = null,
    ) {
    }

    /**
     * The deals not in the trash, the newest first, narrowed by each filter given.
     *
     * @param string|null       $status open, won or lost
     * @param string|null       $text   held by the title, without regard to case; empty for any
     * @param list<string>|null $tags   names or ids of tags, whatever the case of a name: a deal
     *                                  that carries any of them (spec 36.18); null for any deal
     *
     * @return list<Deal>
     *
     * @throws SalesRefused forbidden, invalid status_unknown
     */
    public function deals(?string $status = null, ?string $stageId = null, ?string $ownerUserId = null, ?string $clientPartyId = null, ?string $text = null, ?array $tags = null): array
    {
        $this->access->denyUnlessStaff();
        $text = mb_substr(trim($text ?? ''), 0, self::MAX_TEXT);
        $parsed = null === $status ? null : (DealStatus::tryFrom($status) ?? throw SalesRefused::invalid('status_unknown', 'status', 'The status is open, won or lost.'));
        $tagged = null;
        if (null !== $tags) {
            // A filter that names no tag there is finds nothing, as no deal carries it.
            if (!$this->tags instanceof DealTags) {
                return [];
            }
            $ids = $this->tags->matching($tags);
            if ([] === $ids) {
                return [];
            }
            [$within, $tag] = $this->tags->filter('d');
            $tagged = [$within, $tag, $ids];
        }

        return $this->store->deals(new DealFilter($parsed, $stageId, $ownerUserId, $clientPartyId, '' === $text ? null : $text, $tagged));
    }

    /**
     * The values of a filter by tags, as the REST API and MCP send it: comma separated, each
     * trimmed; null for none.
     *
     * @return list<string>|null
     */
    public static function tagValues(?string $filter): ?array
    {
        if (null === $filter || '' === trim($filter)) {
            return null;
        }

        return array_values(array_filter(array_map(trim(...), explode(',', $filter)), static fn (string $value): bool => '' !== $value));
    }

    /**
     * The deals of a client, the newest first, as its Deals tab shows them.
     *
     * @return list<Deal>
     *
     * @throws SalesRefused forbidden
     */
    public function dealsOfClient(string $clientPartyId): array
    {
        return $this->deals(clientPartyId: $clientPartyId);
    }

    /**
     * @throws SalesRefused forbidden, not_found
     */
    public function deal(string $id): DealDetail
    {
        $this->access->denyUnlessStaff();
        $deal = $this->store->deal($id) ?? throw SalesRefused::notFound('There is no deal with this id. Find it with foresi_search_deals.');
        $lines = $this->store->linesOf($deal->id());
        $links = [];
        foreach ($this->store->linksOf($deal->id()) as $link) {
            $outgoing = $link->fromDealId() === $deal->id();
            $other = $this->store->deal($outgoing ? $link->toDealId() : $link->fromDealId());
            if ($other instanceof Deal) {
                $links[] = new DealLinkView($link, $other, $outgoing);
            }
        }
        $ids = array_map(static fn (DealContact $contact): string => $contact->personId(), $this->store->contactsOf($deal->id()));
        $linked = [];
        foreach ($this->parties->personsOf($deal->clientPartyId()) as $person) {
            $linked[$person->id] = $person;
        }
        $persons = array_values(array_filter(array_map(static fn (string $id): ?PartyPersonSummary => $linked[$id] ?? null, $ids)));
        $reasonId = $deal->lostReasonId();
        $value = DealValues::of($lines);

        return new DealDetail(
            $deal,
            $this->store->stage($deal->stageId()),
            null === $reasonId ? null : $this->store->lostReason($reasonId),
            $lines,
            $value,
            $links,
            $ids,
            $persons,
            $this->billingPlans->of($deal, $lines, $value),
        );
    }

    /**
     * @return list<Stage> in their order; the archived ones after the others, when asked for
     *
     * @throws SalesRefused forbidden
     */
    public function stages(bool $includeArchived = false): array
    {
        $this->access->denyUnlessStaff();

        return $this->store->stages($includeArchived);
    }

    /**
     * @return list<LostReason> in their order; the archived ones after the others, when asked for
     *
     * @throws SalesRefused forbidden
     */
    public function lostReasons(bool $includeArchived = false): array
    {
        $this->access->denyUnlessStaff();

        return $this->store->lostReasons($includeArchived);
    }
}
