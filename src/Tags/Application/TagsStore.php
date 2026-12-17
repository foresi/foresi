<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Tags\Application;

use Foresi\Tags\Domain\Tag;
use Foresi\Tags\Domain\TagLink;

/**
 * Where the tags and their links are kept.
 */
interface TagsStore
{
    /** A tag out of the trash, or null. */
    public function live(string $id): ?Tag;

    /** A tag, in the trash or not, or null. */
    public function any(string $id): ?Tag;

    /** The tag out of the trash with this name, whatever its case, or null. */
    public function named(string $name): ?Tag;

    /**
     * @return list<Tag> the tags out of the trash, by name
     */
    public function all(): array;

    /**
     * @return list<Tag> the tags in the trash, the last trashed first
     */
    public function inTrash(): array;

    /**
     * @return list<Tag> the tags trashed before the moment
     */
    public function trashedBefore(\DateTimeImmutable $moment): array;

    /**
     * @return list<TagLink> the links of a tag, of every kind
     */
    public function linksOfTag(Tag $tag): array;

    /**
     * @return list<TagLink> the links of a record, its trashed tags' too
     */
    public function linksOfRecord(string $kind, string $recordId): array;

    /**
     * @param list<string> $recordIds
     *
     * @return list<TagLink> the links of the records to tags out of the trash, by the tag's name
     */
    public function liveLinksOfRecords(string $kind, array $recordIds): array;

    /**
     * @return array<string, array<string, int>> how many records of each kind carry each tag, by tag id
     */
    public function usage(): array;

    public function add(Tag|TagLink $entity): void;

    public function remove(Tag|TagLink $entity): void;
}
