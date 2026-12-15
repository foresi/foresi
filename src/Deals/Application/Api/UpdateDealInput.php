<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Deals\Application\Api;

use Foresi\Deals\Contract\Field\DealExtension;
use Foresi\Deals\Domain\Deal;
use Foresi\Shared\Application\Field\CustomFieldsOf;
use Foresi\Shared\Contract\Operation\Field;
use Foresi\Shared\Contract\Operation\Omitted;
use Foresi\Shared\Contract\Operation\Operation;

/**
 * A deal changed over the API and MCP (ADR 0032): the fields given change,
 * the rest stay.
 */
#[Operation(
    name: 'deals.update',
    method: 'PATCH',
    path: '/api/v1/deals/{dealId}',
    tool: 'foresi_update_deal',
    scope: 'deals:write',
    title: 'Update a deal',
    description: 'Changes the fields given of a deal and keeps the rest: its title, description, owner, client or contact persons (the whole list, in order; an empty list removes them all). Changing the client replaces the contact persons with those given in the same call, each linked to the new client, or removes them all when none are given; an archived client is refused, and so is a deal linked to other deals until its links are removed. Its stage, status and lines change with their own tools. tag_ids (by id) or tags (by name, a name of no tag creating it) replaces its tags; add_tags and remove_tags, each names or ids, change only those, and go with neither of the two.',
    response: 'SalesDeal',
    staffOnly: true,
)]
final readonly class UpdateDealInput
{
    /**
     * @param list<mixed>|Omitted          $contactPersonIds
     * @param array<string, mixed>|Omitted $customFields
     * @param list<string>|Omitted         $tagIds
     * @param list<string>|Omitted         $tags
     * @param list<string>|Omitted         $addTags
     * @param list<string>|Omitted         $removeTags
     */
    public function __construct(
        #[Field('The id of the deal.', format: 'uuid')]
        public string $dealId,
        #[Field('What is being sold.', maxLength: Deal::MAX_TITLE)]
        public string|Omitted $title = new Omitted(),
        #[Field('Notes on the deal, in Markdown.', maxLength: Deal::MAX_DESCRIPTION)]
        public string|Omitted $description = new Omitted(),
        #[Field('The owner or member who works on it.', format: 'uuid')]
        public string|Omitted $ownerUserId = new Omitted(),
        #[Field('The ids of the client\'s contact persons, in order; they replace the ones before.', items: 'string')]
        public array|Omitted $contactPersonIds = new Omitted(),
        #[Field('The id of another client, a contact of the address book that is not archived (foresi_search_contacts). The contact persons given in the same call are checked against it; without them the deal has none. Refused while the deal is linked to other deals.', format: 'uuid')]
        public string|Omitted $clientPartyId = new Omitted(),
        #[Field('The custom fields to change, by key, as foresi_list_fields lists them for deals; null clears one, a field left out keeps its value.', items: Field::ONE_OBJECT)]
        #[CustomFieldsOf(DealExtension::RECORD)]
        public array|Omitted $customFields = new Omitted(),
        #[Field('The tags of the deal, by id as foresi_list_tags gives them; replaces those it has.', items: 'string')]
        public array|Omitted $tagIds = new Omitted(),
        #[Field('The tags of the deal, by name whatever its case; replaces those it has, a name of no tag creating it.', items: 'string')]
        public array|Omitted $tags = new Omitted(),
        #[Field('Tags to add, each a name or an id; a name of no tag creates it. Keeps the others.', items: 'string')]
        public array|Omitted $addTags = new Omitted(),
        #[Field('Tags to take away, each a name or an id; one the deal does not carry changes nothing.', items: 'string')]
        public array|Omitted $removeTags = new Omitted(),
    ) {
    }
}
