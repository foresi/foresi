<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Contacts\Infrastructure\View;

use Foresi\Contacts\Application\ContactTags;
use Foresi\Party\Contract\Contacts;
use Foresi\Shared\Application\View\Field;
use Foresi\Shared\Application\View\FieldType;
use Foresi\Shared\Application\View\ListFieldCatalog;

/**
 * A contact's tags as a field of the contact list (spec 36.18), where the Tags module
 * is installed: read in its links to tags out of the trash, so "is not" and "is empty"
 * hold when none matches. The filter sheet picks them with the picker of the Tags module.
 */
final readonly class ContactTagFields implements ListFieldCatalog
{
    public function __construct(private ?ContactTags $tags = null)
    {
    }

    public function fields(string $listKey): array
    {
        if (Contacts::LIST !== $listKey || !$this->tags instanceof ContactTags) {
            return [];
        }
        [$within, $tag] = $this->tags->filter(Contacts::ALIAS);

        return [new Field(AddressBookLists::TAGS, FieldType::Reference, 'contacts.field.tags', source: AddressBookLists::SOURCE_TAG, expression: $tag, within: $within)];
    }
}
