<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Tags\Application;

use Foresi\Shared\Contract\Operation\Omitted;
use Foresi\Shared\Contract\UnitOfWork;
use Foresi\Shared\Domain\Id;
use Foresi\Tags\Application\Api\CreateTagInput;
use Foresi\Tags\Application\Api\MergeTagsInput;
use Foresi\Tags\Application\Api\RestoreTagInput;
use Foresi\Tags\Application\Api\TrashTagInput;
use Foresi\Tags\Application\Api\UpdateTagInput;
use Foresi\Tags\Domain\InvalidTagName;
use Foresi\Tags\Domain\Tag;
use Foresi\Tags\Domain\TagColour;
use Foresi\Tags\Domain\TagLink;
use Psr\Clock\ClockInterface;

/**
 * The staff keep the one list of tags of the firm (spec 36.18, D2): create,
 * rename, recolour, merge, trash and restore, on the screen, over REST and MCP
 * alike. A name is taken whatever its case, but only by a tag out of the trash.
 */
final readonly class TagWrites
{
    public function __construct(
        private TagsStore $store,
        private TagTargets $targets,
        private TagsAccess $access,
        private UnitOfWork $unit,
        private ClockInterface $clock,
    ) {
    }

    /**
     * @throws TagsRefused
     */
    public function create(CreateTagInput $input): Tag
    {
        $this->access->assertMayCreate();
        $name = $this->name($input->name);
        $this->assertFree($name, null);
        $colour = null === $input->colour
            ? TagColour::next(array_map(static fn (Tag $tag): TagColour => $tag->colour(), $this->store->all()))
            : $this->colour($input->colour);
        $tag = new Tag($name, $colour, $this->now(), $this->access->userId());

        return $this->unit->run(function () use ($tag): Tag {
            $this->store->add($tag);

            return $tag;
        });
    }

    /**
     * @throws TagsRefused
     */
    public function update(UpdateTagInput $input): Tag
    {
        $tag = $this->liveTag($input->tagId);
        $name = $input->name instanceof Omitted ? null : $this->name($input->name);
        $colour = $input->colour instanceof Omitted ? null : $this->colour($input->colour);
        if (null !== $name) {
            $this->assertFree($name, $tag);
        }

        return $this->unit->run(static function () use ($tag, $name, $colour): Tag {
            if (null !== $name) {
                $tag->rename($name);
            }
            if ($colour instanceof TagColour) {
                $tag->recolour($colour);
            }

            return $tag;
        });
    }

    /**
     * Gives every record of the merged tags the tag that stays, once, and
     * deletes the merged tags for good (spec 36.18, D4). Each link removed and
     * added is audited under its record, and each record's module is told.
     *
     * @throws TagsRefused
     */
    public function merge(MergeTagsInput $input): MergedTags
    {
        $target = $this->liveTag($input->tagId);
        $merged = [];
        foreach ($input->mergedTagIds as $id) {
            if ($id === $target->id()) {
                throw TagsRefused::mergeIntoItself();
            }
            $merged[$id] = (Id::isValid($id) ? $this->store->live($id) : null) ?? throw TagsRefused::tagNotFound('mergedTagIds', $id);
        }
        if ([] === $merged) {
            throw TagsRefused::invalid('merged_tags_required', 'mergedTagIds', 'Name at least one tag to merge into this one.');
        }

        return $this->unit->run(function () use ($target, $merged): MergedTags {
            $now = $this->now();
            $carrying = [];
            foreach ($this->store->linksOfTag($target) as $link) {
                $carrying[$link->kind().':'.$link->recordId()] = $link;
            }
            $changed = [];
            foreach ($merged as $tag) {
                foreach ($this->store->linksOfTag($tag) as $link) {
                    $key = $link->kind().':'.$link->recordId();
                    $link->rootedAt($this->targets->auditRoot($link->kind(), $link->recordId()));
                    $this->store->remove($link);
                    if (!isset($carrying[$key])) {
                        $added = new TagLink($target, $link->kind(), $link->recordId(), $now, $this->access->userId());
                        $added->rootedAt($this->targets->auditRoot($link->kind(), $link->recordId()));
                        $this->store->add($added);
                        $carrying[$key] = $added;
                    }
                    $changed[$key] = [$link->kind(), $link->recordId()];
                }
                $this->store->remove($tag);
            }
            foreach ($changed as [$kind, $recordId]) {
                $this->targets->changed($kind, $recordId);
            }

            return new MergedTags($target, \count($merged), \count($changed));
        });
    }

    /**
     * @throws TagsRefused
     */
    public function trash(TrashTagInput $input): Tag
    {
        $tag = $this->anyTag($input->tagId);

        return $this->unit->run(function () use ($tag): Tag {
            $tag->trash($this->access->userId(), $this->now());

            return $tag;
        });
    }

    /**
     * Takes the tag out of the trash, back on the records it was on.
     *
     * @throws TagsRefused
     */
    public function restore(RestoreTagInput $input): Tag
    {
        $tag = $this->anyTag($input->tagId);
        if (!$tag->isDeleted()) {
            return $tag;
        }
        $other = $this->store->named($tag->name());
        if ($other instanceof Tag) {
            throw TagsRefused::restoreTaken($other->id());
        }

        return $this->unit->run(static function () use ($tag): Tag {
            $tag->restore();

            return $tag;
        });
    }

    private function anyTag(string $id): Tag
    {
        $this->access->assertStaff();

        return (Id::isValid($id) ? $this->store->any($id) : null) ?? throw TagsRefused::notFound();
    }

    private function liveTag(string $id): Tag
    {
        $tag = $this->anyTag($id);
        if ($tag->isDeleted()) {
            throw TagsRefused::trashed();
        }

        return $tag;
    }

    private function assertFree(string $name, ?Tag $self): void
    {
        $other = $this->store->named($name);
        if ($other instanceof Tag && $other->id() !== $self?->id()) {
            throw TagsRefused::nameTaken($other->id());
        }
    }

    private function name(string $name): string
    {
        try {
            return Tag::cleanName($name);
        } catch (InvalidTagName $invalid) {
            throw TagsRefused::invalid('' === trim($name) ? 'name_required' : 'name_too_long', 'name', $invalid->getMessage());
        }
    }

    private function colour(string $colour): TagColour
    {
        return TagColour::tryFrom($colour) ?? throw TagsRefused::invalid('colour_unknown', 'colour', \sprintf('A colour is one of %s.', implode(', ', array_map(static fn (TagColour $colour): string => $colour->value, TagColour::cases()))));
    }

    private function now(): \DateTimeImmutable
    {
        return \DateTimeImmutable::createFromInterface($this->clock->now());
    }
}
