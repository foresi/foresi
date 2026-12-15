<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Contacts\Infrastructure\View;

use Foresi\Party\Application\View\ContactLists;
use Foresi\Shared\Application\View\ListDefinitionSource;

/**
 * The contact list and its views, registered with the address book: its fields
 * are the attributes of the address book's data source (ContactSource), so an
 * instance without the contacts module has no such list. Where the Tags module is
 * installed, a contact's tags are a field of it too (ContactTagFields).
 */
final readonly class AddressBookLists implements ListDefinitionSource
{
    /** The field of a contact's tags (spec 36.18). */
    public const string TAGS = 'tags';

    /** What a tags reference points to: a tag of the firm, picked with the picker of the Tags module. */
    public const string SOURCE_TAG = 'tag';

    public function __construct(private ContactLists $lists)
    {
    }

    public function lists(): iterable
    {
        yield $this->lists->list();
    }
}
