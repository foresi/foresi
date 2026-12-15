<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Work\Integration\Tags;

use Foresi\Tags\Contract\TagChange;
use Foresi\Tags\Contract\Tags;
use Foresi\Tags\Contract\TagView;
use Foresi\Work\Application\TaskTag;
use Foresi\Work\Application\TaskTags;
use Symfony\Component\DependencyInjection\Attribute\AsAlias;

/**
 * The tags of tasks, kept by the Tags module (spec 36.18).
 */
#[AsAlias(TaskTags::class)]
final readonly class TagsTaskTags implements TaskTags
{
    public function __construct(private Tags $tags)
    {
    }

    public function of(array $taskIds): array
    {
        return array_map(static fn (array $views): array => array_map(self::tag(...), $views), $this->tags->of(TaskTagTarget::KIND, $taskIds));
    }

    public function all(): array
    {
        return array_map(self::tag(...), $this->tags->all());
    }

    public function changed(array $current, ?array $ids, ?array $names, array $add, array $remove): array
    {
        return $this->tags->changed($current, new TagChange($ids, $names, $add, $remove));
    }

    public function set(string $taskId, array $tagIds): void
    {
        $this->tags->set(TaskTagTarget::KIND, $taskId, $tagIds);
    }

    public function filter(string $alias): array
    {
        $relation = $this->tags->relation(TaskTagTarget::KIND, $alias);
        // The name is read on the tag's alias, whose id the filter compares.
        $tag = strstr((string) $relation->name, '.', true);
        if (false === $tag || null === $relation->within) {
            throw new \LogicException('The relation of tags reads their names in their rows.');
        }

        return [$relation->within, $tag.'.id'];
    }

    private static function tag(TagView $view): TaskTag
    {
        return new TaskTag($view->id, $view->name, $view->colour);
    }
}
