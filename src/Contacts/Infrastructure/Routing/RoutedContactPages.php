<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Contacts\Infrastructure\Routing;

use Foresi\Party\Contract\ContactPages;
use Foresi\Shared\Infrastructure\Http\ScreenUrls;

/**
 * The address book's pages of a contact, for the modules that link a party.
 */
final readonly class RoutedContactPages implements ContactPages
{
    public function __construct(private ScreenUrls $urls)
    {
    }

    public function urlFor(string $id, array $query = []): ?string
    {
        return $this->urls->of('app_contact_show', ['id' => $id] + $query);
    }

    public function editUrlFor(string $id): ?string
    {
        return $this->urls->of('app_contact_edit', ['id' => $id]);
    }

    public function newUrl(array $query = []): ?string
    {
        return $this->urls->of('app_contact_new', $query);
    }
}
