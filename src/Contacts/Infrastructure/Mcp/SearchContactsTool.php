<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Contacts\Infrastructure\Mcp;

use Foresi\Contacts\Application\ContactTags;
use Foresi\Contacts\Infrastructure\Api\ContactListQuery;
use Foresi\Contacts\Infrastructure\Api\ContactPayload;
use Foresi\Party\Application\PartyNotAllowed;
use Foresi\Party\Application\Query\ContactList;
use Foresi\Party\Application\View\ContactLists;
use Foresi\Party\Domain\PartyRole;
use Foresi\Shared\Application\Api\ScopeGuard;
use Foresi\Shared\Application\View\AppliedView;
use Foresi\Shared\Application\View\SavedViewRefused;
use Foresi\Shared\Application\View\SavedViews;
use Foresi\Shared\Contract\Mcp\ReadTool;
use Foresi\Shared\Contract\Mcp\ToolOutput;
use Foresi\Shared\Contract\Mcp\ToolRefusal;
use Foresi\Shared\Contract\Mcp\ToolSchema;
use Foresi\Shared\Domain\View\SavedView;
use Foresi\Shared\Infrastructure\Mcp\ToolArguments;
use Foresi\Shared\Infrastructure\View\Api\ViewJson;

/**
 * The address book of the organisation, narrowed and paged as GET
 * /api/v1/contacts does it, each contact as the API writes it.
 */
final readonly class SearchContactsTool implements ReadTool
{
    public function __construct(private ContactList $list, private ToolArguments $arguments, private SavedViews $views, private ScopeGuard $scope, private ViewJson $json, private ContactLists $lists, private ContactPayload $payload, private ?ContactTags $tags = null)
    {
    }

    public function name(): string
    {
        return 'foresi_search_contacts';
    }

    public function title(): string
    {
        return 'Search contacts';
    }

    public function scope(): string
    {
        return 'contacts:read';
    }

    public function description(): string
    {
        return 'Searches the address book of the organisation (customers, suppliers, partners and authorities, companies and persons), newest first. Archived contacts are left out unless archived is true. '
            .'Every argument narrows the search; with none, it returns the newest contacts. '
            .'view_id lists what a saved view holds (find views with foresi_list_views; it needs the views:read scope) and filter adds conditions in the format of foresi_list_lists, such as {"conditions": [{"field": "role", "op": "is", "value": "supplier"}]}; a condition on archived decides it instead of the archived argument; tag keeps those that carry any of the tags given. '
            .'Returns {items, next_cursor, applied_view}: each contact has its id, kind, name, roles, registration country and number, VAT id, general e-mail, billing address, whether it is archived, its tags ({id, name, colour}) and its custom_fields by key; a filterable custom field is a field of filter by its key (see foresi_list_fields). '
            .'When next_cursor is not null, more contacts match: call again with the same arguments and next_cursor as cursor. '
            .'Use foresi_get_contact for the addresses, e-mails, bank accounts and contact persons of one contact; its id is the customer_id of foresi_search_invoices.';
    }

    public function inputSchema(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'query' => ['type' => 'string', 'description' => 'Text looked for in the name, the registration number, the VAT id and the e-mail addresses.'],
                'role' => ToolSchema::choiceSchema(array_column(PartyRole::cases(), 'value'), 'Only contacts with this role.'),
                'archived' => ['type' => 'boolean', 'default' => false, 'description' => 'True returns only the archived contacts, false only those that are not.'],
                'registration_number' => ['type' => 'string', 'description' => 'Only the contact with this company registration number; spaces and punctuation are ignored.'],
                'vat_id' => ['type' => 'string', 'description' => 'Only the contact with this VAT id, such as CZ12345678; spaces and case are ignored.'],
                'view_id' => ['type' => 'string', 'description' => 'Only the contacts a saved view of the list party.contacts holds: its id as foresi_list_views gives it, or the system key of a view a module ships, such as "party.contacts.customers".'],
                'tag' => ['type' => 'array', 'items' => ['type' => 'string', 'description' => 'A tag: its id as foresi_list_tags gives it, or its name whatever its case.'], 'description' => 'Only the contacts with any of these tags.'],
                'filter' => ['type' => 'object', 'description' => 'Conditions all contacts meet, {"conditions": [{"field", "op", "value"}]}, checked against the list party.contacts; its fields and operators are in foresi_list_lists.'],
            ] + ToolSchema::pagingSchema(),
            'additionalProperties' => false,
        ];
    }

    public function call(array $arguments): ToolOutput
    {
        $query = new ContactListQuery(
            ToolSchema::text($arguments, 'query') ?? '',
            ToolSchema::text($arguments, 'role'),
            ToolSchema::flag($arguments, 'archived'),
            ToolSchema::text($arguments, 'registration_number'),
            ToolSchema::text($arguments, 'vat_id'),
            ToolSchema::limit($arguments),
            ToolSchema::text($arguments, 'cursor'),
            tag: \is_array($arguments['tag'] ?? null) && [] !== $arguments['tag'] ? implode(',', array_map(static fn (mixed $one): string => \is_string($one) ? $one : '', $arguments['tag'])) : null,
        );
        $this->arguments->validate($query);
        $afterId = ToolArguments::afterId($query->cursor);
        $viewId = ToolSchema::text($arguments, 'view_id');
        if (null !== $viewId && !$this->scope->allows(AppliedView::VIEWS_SCOPE)) {
            throw new ToolRefusal(ToolRefusal::INSUFFICIENT_SCOPE, \sprintf('The token does not have the "%s" scope a saved view needs.', AppliedView::VIEWS_SCOPE));
        }
        try {
            $applied = AppliedView::of($this->views, $this->scope, $this->lists->list(), $viewId, $arguments['filter'] ?? null);
            // Without the Tags module no contact carries a tag, so a filter by tags finds none.
            $slice = $query->findsNone($this->tags) ? null : $this->list->slice($query->filter($applied->filter, $this->tags), $afterId, $query->limit);
        } catch (SavedViewRefused $refused) {
            throw ToolRefusal::of($refused);
        } catch (PartyNotAllowed) {
            throw ToolRefusal::forbidden('Only the owners and members of the organisation read its contacts.');
        }
        $page = ToolArguments::page($slice instanceof \Foresi\Party\Application\Query\ContactSlice ? $this->payload->rows($slice->rows) : [], $slice instanceof \Foresi\Party\Application\Query\ContactSlice && $slice->hasMore ? $slice->lastId() : null, 'contact', 'contacts');
        if (!$applied->view instanceof SavedView) {
            return new ToolOutput($page->data + ['applied_view' => null], $page->summary);
        }
        $view = $this->json->view($applied->view);

        return new ToolOutput($page->data + ['applied_view' => $view], \sprintf('Through the view %s: %s', \is_string($view['name']) ? $view['name'] : '', $page->summary));
    }
}
