<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Contacts\Infrastructure\Api;

use Foresi\Contacts\Application\ContactTags;
use Foresi\Party\Application\Query\ContactDetail;
use Foresi\Party\Application\Query\ContactRow;
use Foresi\Party\Contract\Field\ContactExtension;
use Foresi\Shared\Application\Field\CustomFieldPayload;

/**
 * Contacts as the REST API and the MCP tools answer them: ContactJson with their
 * custom fields (ADR 0045) and their tags (spec 36.18), each {id, name, colour},
 * none where the Tags module is not installed; each read in one go for all of them.
 */
final readonly class ContactPayload
{
    public function __construct(private CustomFieldPayload $customFields, private ?ContactTags $tags = null)
    {
    }

    /**
     * @param list<ContactRow> $contacts
     *
     * @return list<array<string, mixed>>
     */
    public function rows(array $contacts): array
    {
        return $this->attached(array_map(static fn (ContactRow $contact): string => $contact->id, $contacts), array_map(ContactJson::row(...), $contacts));
    }

    /**
     * @return array<string, mixed>
     */
    public function detail(ContactDetail $detail): array
    {
        return $this->attached([$detail->contact->id], [ContactJson::detail($detail)])[0];
    }

    /**
     * @param list<string>               $ids  the contacts' ids, in the order of their rows
     * @param list<array<string, mixed>> $rows
     *
     * @return list<array<string, mixed>>
     */
    private function attached(array $ids, array $rows): array
    {
        $tags = !$this->tags instanceof ContactTags || [] === $ids ? [] : $this->tags->of($ids);
        $rows = array_map(static fn (string $id, array $row): array => $row + ['tags' => $tags[$id] ?? []], $ids, $rows);

        return $this->customFields->attach(ContactExtension::RECORD, $rows);
    }
}
