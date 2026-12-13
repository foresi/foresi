<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Tags\Application;

use Foresi\Audit\Domain\AuditRootRef;
use Foresi\Shared\Contract\UnitOfWork;
use Foresi\Shared\Domain\Id;
use Foresi\Tags\Contract\Tags;
use Foresi\Tags\Contract\TagTarget;
use Foresi\Tags\Contract\TagView;
use Foresi\Tags\Domain\Tag;
use Foresi\Tags\Domain\TagLink;
use Foresi\Ui\Contract\Relation;
use Psr\Clock\ClockInterface;

/**
 * The tags of other modules' records (Contract\Tags). Who sees and changes a
 * record's tags is the record's module's to say (TagTarget); a tag in the trash
 * keeps its links but shows on no record, and a set leaves those links alone.
 */
final readonly class RecordTags implements Tags
{
    private const string NAME = '/^[a-z][a-z0-9_]*$/';

    public function __construct(
        private TagsStore $store,
        private TagTargets $targets,
        private TagsAccess $access,
        private UnitOfWork $unit,
        private ClockInterface $clock,
    ) {
    }

    public function of(string $kind, array $ids): array
    {
        $ids = Id::onlyUuids($ids);
        if ([] === $ids) {
            return [];
        }
        $tags = [];
        foreach ($this->store->liveLinksOfRecords($kind, $ids) as $link) {
            $tag = $link->tag();
            $tags[$link->recordId()][] = new TagView($tag->id(), $tag->name(), $tag->colour()->value);
        }

        return $tags;
    }

    public function set(string $kind, string $id, array $tagIds): void
    {
        $target = $this->targets->target($kind);
        if (!$target instanceof TagTarget || !Id::isValid($id) || !$target->canTag($kind, $id)) {
            throw TagsRefused::recordNotFound($kind);
        }
        $wanted = [];
        foreach ($tagIds as $tagId) {
            $wanted[$tagId] = (Id::isValid($tagId) ? $this->store->live($tagId) : null) ?? throw TagsRefused::tagNotFound('tagIds', $tagId);
        }

        $this->unit->run(function () use ($kind, $id, $wanted): void {
            $root = $this->targets->auditRoot($kind, $id);
            $changed = false;
            foreach ($this->store->linksOfRecord($kind, $id) as $link) {
                $tag = $link->tag();
                if ($tag->isDeleted()) {
                    continue;
                }
                if (isset($wanted[$tag->id()])) {
                    unset($wanted[$tag->id()]);
                    continue;
                }
                $link->rootedAt($root);
                $this->store->remove($link);
                $changed = true;
            }
            foreach ($wanted as $tag) {
                $this->store->add($this->link($tag, $kind, $id, $root));
                $changed = true;
            }
            if ($changed) {
                $this->targets->changed($kind, $id);
            }
        });
    }

    public function relation(string $kind, string $alias): Relation
    {
        if (1 !== preg_match(self::NAME, $kind) || 1 !== preg_match(self::NAME, $alias)) {
            throw new \InvalidArgumentException(\sprintf('A tagged kind and the alias of its record are snake case, not "%s" and "%s".', $kind, $alias));
        }

        return new Relation(
            'tags',
            'tags.relation.tags',
            within: \sprintf("%s tags_link, %s tags_tag WHERE tags_link.tag = tags_tag AND tags_tag.deletedAt IS NULL AND tags_link.kind = '%s' AND tags_link.recordId = %s.id", TagLink::class, Tag::class, $kind, $alias),
            name: 'tags_tag.name',
            nameLabel: 'tags.relation.name',
        );
    }

    private function link(Tag $tag, string $kind, string $id, ?AuditRootRef $root): TagLink
    {
        $link = new TagLink($tag, $kind, $id, \DateTimeImmutable::createFromInterface($this->clock->now()), $this->access->userId());
        $link->rootedAt($root);

        return $link;
    }
}
