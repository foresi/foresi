<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Contacts\Integration\Tags;

use Foresi\Contacts\Application\ContactTags;
use Foresi\Contacts\Contract\ContactImportColumn;
use Foresi\Contacts\Contract\ContactImportColumns;

/**
 * The tags of a contact in the import and the export of contacts (spec 36.18):
 * one column of names separated by commas, as the export writes them. A cell
 * gives the contact exactly the tags it names, whatever their case, and a name
 * of no tag makes one; an empty cell changes nothing, or takes every tag away
 * when the import clears blank cells. An undo of an update gives back the tags
 * the contact had that are still out of the trash; the tags the import made
 * stay, for whoever uses them since.
 */
final readonly class ContactTagsImport implements ContactImportColumns
{
    public const string FIELD = 'tags';

    /** The longest name of a tag, as the Tags module takes it. */
    private const int MAX_NAME = 60;

    public function __construct(private ContactTags $tags)
    {
    }

    public function key(): string
    {
        return 'tags';
    }

    public function columns(): array
    {
        return [new ContactImportColumn(self::FIELD, 'import.field.party.tags', 'text', ['stitky', 'stitek', 'tags', 'tag'])];
    }

    public function check(array $values): array
    {
        foreach (self::names($values[self::FIELD] ?? null) as $name) {
            if (mb_strlen($name) > self::MAX_NAME) {
                return [self::FIELD => ['import.error.too_long', ['value' => $name, 'max' => self::MAX_NAME]]];
            }
        }

        return [];
    }

    public function write(string $contactId, array $values, bool $clear, bool $created): void
    {
        if (!\array_key_exists(self::FIELD, $values) || (null === $values[self::FIELD] && !$clear)) {
            return;
        }
        $names = self::names($values[self::FIELD]);
        $current = $this->current($contactId);
        $ids = [] === $names ? [] : $this->tags->changed($current, null, $names, [], []);
        if (self::same($ids, $current)) {
            return;
        }
        $this->tags->set($contactId, $ids);
    }

    public function snapshot(string $contactId): array
    {
        return ['ids' => $this->current($contactId)];
    }

    public function restore(string $contactId, array $snapshot): void
    {
        $ids = array_values(array_filter(\is_array($snapshot['ids'] ?? null) ? $snapshot['ids'] : [], 'is_string'));
        // A tag moved to the trash since stays off the contact.
        $live = [] === $ids ? [] : $this->tags->matching($ids);
        if (!self::same($live, $this->current($contactId))) {
            $this->tags->set($contactId, $live);
        }
    }

    public function export(string $contactId): array
    {
        return [self::FIELD => implode(', ', array_column($this->tags->on($contactId), 'name'))];
    }

    /**
     * @return list<string>
     */
    private function current(string $contactId): array
    {
        return array_column($this->tags->on($contactId), 'id');
    }

    /**
     * The names a cell holds: separated by commas, without the empty ones.
     *
     * @return list<string>
     */
    private static function names(mixed $cell): array
    {
        if (!\is_string($cell)) {
            return [];
        }

        return array_values(array_filter(array_map(trim(...), explode(',', $cell)), static fn (string $name): bool => '' !== $name));
    }

    /**
     * @param list<string> $a
     * @param list<string> $b
     */
    private static function same(array $a, array $b): bool
    {
        sort($a);
        sort($b);

        return $a === $b;
    }
}
