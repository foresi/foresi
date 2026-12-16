<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Tags\Application;

use Foresi\Audit\Application\AuditTrail;
use Foresi\Audit\Domain\AuditAction;
use Foresi\Audit\Domain\AuditRootRef;
use Foresi\Shared\Contract\UnitOfWork;
use Foresi\Shared\Domain\Id;
use Foresi\Tags\Application\Api\CreateTagInput;
use Foresi\Tags\Contract\TagChange;
use Foresi\Tags\Contract\Tags;
use Foresi\Tags\Contract\TagTarget;
use Foresi\Tags\Contract\TagView;
use Foresi\Tags\Domain\InvalidTagName;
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
        private TagWrites $writes,
        private AuditTrail $trail,
    ) {
    }

    public function of(string $kind, array $ids): array
    {
        $tags = [];
        foreach ($this->store->liveLinksOfRecords($kind, Id::onlyUuids($ids)) as $link) {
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

    public function all(): array
    {
        // By name whatever its case, the same on every database, as a picker lists them.
        $tags = $this->store->all();
        usort($tags, static fn (Tag $a, Tag $b): int => [Tag::fold($a->name()), $a->id()] <=> [Tag::fold($b->name()), $b->id()]);

        return array_map(static fn (Tag $tag): TagView => new TagView($tag->id(), $tag->name(), $tag->colour()->value), $tags);
    }

    public function changed(array $current, TagChange $change): array
    {
        $replacing = (int) (null !== $change->ids) + (int) (null !== $change->names);
        if ($replacing > 1 || (1 === $replacing && ([] !== $change->add || [] !== $change->remove))) {
            throw TagsRefused::changeConflict();
        }
        $created = [];
        if (null !== $change->ids) {
            $ids = array_map(fn (string $id): string => ((Id::isValid($id) ? $this->store->live($id) : null) ?? throw TagsRefused::tagNotFound('tagIds', $id))->id(), $change->ids);

            return array_values(array_unique($ids));
        }
        if (null !== $change->names) {
            return array_values(array_unique(array_map(fn (string $name): string => $this->named($name, 'tags', $created)->id(), $change->names)));
        }
        $ids = array_values(array_unique($current));
        foreach ($change->add as $value) {
            $id = $this->named($value, 'addTags', $created)->id();
            if (!\in_array($id, $ids, true)) {
                $ids[] = $id;
            }
        }
        foreach ($change->remove as $value) {
            $tag = $this->found($value);
            if ($tag instanceof Tag) {
                $ids = array_values(array_filter($ids, static fn (string $id): bool => $id !== $tag->id()));
            }
        }

        return $ids;
    }

    public function matching(array $values): array
    {
        $ids = [];
        foreach ($values as $value) {
            $tag = $this->found($value);
            if ($tag instanceof Tag) {
                $ids[] = $tag->id();
            }
        }

        return array_values(array_unique($ids));
    }

    public function historyChange(string $entityClass, array $changes): ?array
    {
        if (TagLink::class !== $entityClass || !isset($changes['tag'])) {
            return null;
        }
        $removed = null === ($changes['tag'][1] ?? null);
        $id = $changes['tag'][$removed ? 0 : 1] ?? null;
        if (!\is_string($id) || !Id::isValid($id)) {
            return null;
        }

        return ['name' => $this->store->any($id)?->name() ?? $this->lastName($id), 'removed' => $removed];
    }

    public function forget(string $kind, string $id): void
    {
        if (!Id::isValid($id)) {
            return;
        }
        $this->unit->run(function () use ($kind, $id): void {
            foreach ($this->store->linksOfRecord($kind, $id) as $link) {
                $this->store->remove($link);
            }
        });
    }

    /**
     * The tag a value names: the tag of an id, or the tag of a name, created when
     * the person may create tags. A value shaped as an id is an id.
     *
     * @param array<string, Tag> $created the tags created by this change, by folded name
     */
    private function named(string $value, string $field, array &$created): Tag
    {
        if (Id::isValid($value)) {
            return $this->store->live($value) ?? throw TagsRefused::tagNotFound($field, $value);
        }
        try {
            $name = Tag::cleanName($value);
        } catch (InvalidTagName $invalid) {
            throw TagsRefused::invalid('' === trim($value) ? 'name_required' : 'name_too_long', $field, $invalid->getMessage());
        }
        $key = Tag::fold($name);
        $tag = $created[$key] ?? $this->store->named($name);
        if ($tag instanceof Tag) {
            return $tag;
        }
        if (!$this->access->mayCreate()) {
            throw TagsRefused::tagNamed($field, $name);
        }

        return $created[$key] = $this->writes->create(new CreateTagInput($name));
    }

    /**
     * The tag out of the trash a value names, an id or a name, or null.
     */
    private function found(string $value): ?Tag
    {
        if (Id::isValid($value)) {
            return $this->store->live($value);
        }
        try {
            return $this->store->named(Tag::cleanName($value));
        } catch (InvalidTagName) {
            return null;
        }
    }

    /**
     * The last name of a tag deleted for good, from its own history.
     */
    private function lastName(string $tagId): string
    {
        $name = '';
        foreach ($this->trail->rootHistory(Tag::class, $tagId) as $entry) {
            $value = $entry->changes()['name'][AuditAction::Deleted === $entry->action() ? 0 : 1] ?? null;
            $name = \is_string($value) ? $value : $name;
        }

        return $name;
    }

    private function link(Tag $tag, string $kind, string $id, ?AuditRootRef $root): TagLink
    {
        $link = new TagLink($tag, $kind, $id, \DateTimeImmutable::createFromInterface($this->clock->now()), $this->access->userId());
        $link->rootedAt($root);

        return $link;
    }
}
