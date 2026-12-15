<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Contacts\Infrastructure\Api;

use Foresi\Contacts\Application\ContactTags;
use Foresi\Contacts\Infrastructure\View\AddressBookLists;
use Foresi\Party\Application\Query\ContactSliceFilter;
use Foresi\Party\Domain\PartyRole;
use Foresi\Shared\Application\View\Condition;
use Foresi\Shared\Application\View\ViewFilter;
use Symfony\Component\Serializer\Attribute\SerializedName;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * The query string of GET /api/v1/contacts. Every parameter narrows the list; the tags
 * are a condition on the list's field of them (spec 36.18), so they mean what its filter
 * means.
 */
final readonly class ContactListQuery
{
    /** No tag has this id: what a filter by tags names when it names none that exists. */
    private const string NO_TAG = '00000000-0000-0000-0000-000000000000';

    public function __construct(
        public string $q = '',
        #[Assert\Choice(choices: ['customer', 'supplier', 'partner', 'authority'])]
        public ?string $role = null,
        public bool $archived = false,
        #[SerializedName('registration_number')]
        public ?string $registrationNumber = null,
        #[SerializedName('vat_id')]
        public ?string $vatId = null,
        #[Assert\Range(min: 1, max: 100)]
        public int $limit = 25,
        public ?string $cursor = null,
        // A saved view's id or system key, such as "party.contacts.customers" (spec D13).
        public ?string $view = null,
        // D4 JSON, {"conditions": [...]}, joined with the view's by AND.
        public ?string $filter = null,
        // Tags, comma separated, each an id or a name whatever its case: a contact with any of them.
        public ?string $tag = null,
    ) {
    }

    /**
     * @param ViewFilter|null $view the conditions of the view and the filter applied
     */
    public function filter(?ViewFilter $view = null, ?ContactTags $tags = null): ContactSliceFilter
    {
        $values = $this->tagValues();
        if (null !== $values && $tags instanceof ContactTags) {
            $ids = $tags->matching($values);
            $view = ($view ?? new ViewFilter())->with(new Condition(AddressBookLists::TAGS, 'is_any_of', [] === $ids ? [self::NO_TAG] : $ids));
        }

        return new ContactSliceFilter(
            trim($this->q),
            null === $this->role ? null : PartyRole::from($this->role),
            $this->archived,
            $this->registrationNumber,
            $this->vatId,
            $view,
        );
    }

    /**
     * Whether the query names tags where the Tags module is not installed: no contact
     * carries one, so it finds none.
     */
    public function findsNone(?ContactTags $tags): bool
    {
        return null !== $this->tagValues() && !$tags instanceof ContactTags;
    }

    /**
     * The values of the filter by tags, comma separated, each trimmed; null for none.
     *
     * @return list<string>|null
     */
    private function tagValues(): ?array
    {
        if (null === $this->tag || '' === trim($this->tag)) {
            return null;
        }

        return array_values(array_filter(array_map(trim(...), explode(',', $this->tag)), static fn (string $value): bool => '' !== $value));
    }
}
