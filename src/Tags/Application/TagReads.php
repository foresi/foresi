<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Tags\Application;

use Foresi\Identity\Application\UserRepository;
use Foresi\Shared\Domain\Id;
use Foresi\Tags\Domain\Tag;

/**
 * The tags of the firm for the staff, with how many records of each kind carry
 * them. The counts are of every record, also those the person does not see.
 */
final readonly class TagReads
{
    public function __construct(private TagsStore $store, private TagsAccess $access, private UserRepository $users)
    {
    }

    /**
     * @return list<TagSummary> the tags out of the trash by name, or those in it, the last trashed first
     *
     * @throws TagsRefused forbidden
     */
    public function list(bool $trashed = false): array
    {
        $this->access->assertStaff();

        return $this->summaries($trashed ? $this->store->inTrash() : $this->store->all());
    }

    /**
     * @return list<TagSummary> the tags out of the trash and those in it
     *
     * @throws TagsRefused forbidden
     */
    public function everything(): array
    {
        $this->access->assertStaff();

        return $this->summaries([...$this->store->all(), ...$this->store->inTrash()]);
    }

    /**
     * @throws TagsRefused forbidden, not_found
     */
    public function one(string $id): TagSummary
    {
        $this->access->assertStaff();
        $tag = (Id::isValid($id) ? $this->store->any($id) : null) ?? throw TagsRefused::notFound();

        return $this->summaries([$tag])[0];
    }

    /**
     * @param list<Tag> $tags
     *
     * @return list<TagSummary>
     */
    private function summaries(array $tags): array
    {
        $usage = [] === $tags ? [] : $this->store->usage();
        $deleters = array_values(array_unique(array_filter(array_map(static fn (Tag $tag): ?string => $tag->deletedBy(), $tags), \is_string(...))));
        $names = [] === $deleters ? [] : $this->users->namesOf($deleters);

        return array_map(static fn (Tag $tag): TagSummary => new TagSummary(
            $tag->id(),
            $tag->name(),
            $tag->colour(),
            $usage[$tag->id()] ?? [],
            $tag->createdAt(),
            $tag->deletedAt(),
            null === $tag->deletedBy() ? null : ($names[$tag->deletedBy()] ?? null),
        ), $tags);
    }
}
