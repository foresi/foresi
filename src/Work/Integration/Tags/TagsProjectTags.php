<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Work\Integration\Tags;

use Foresi\Identity\Contract\StaffCheck;
use Foresi\Tags\Contract\TagChange;
use Foresi\Tags\Contract\Tags;
use Foresi\Tags\Contract\TagView;
use Foresi\Work\Application\ProjectTags;
use Symfony\Component\DependencyInjection\Attribute\AsAlias;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Contracts\Service\ResetInterface;

/**
 * The tags of projects, kept by the Tags module (spec 36.18). The tags a list's page
 * read for its rows are kept for its cells until the end of the request.
 */
#[AsAlias(ProjectTags::class)]
final class TagsProjectTags implements ProjectTags, ResetInterface
{
    /** @var array<string, list<array{id: string, name: string, colour: string}>> by project id */
    private array $read = [];

    public function __construct(
        private readonly Tags $tags,
        private readonly StaffCheck $staff,
        private readonly UrlGeneratorInterface $urls,
    ) {
    }

    public function of(array $projectIds): array
    {
        $tags = array_map(static fn (array $views): array => array_map(static fn (TagView $view): array => $view->toArray(), $views), $this->tags->of(ProjectTagTarget::KIND, $projectIds));
        foreach ($projectIds as $id) {
            $this->read[$id] = $tags[$id] ?? [];
        }

        return $tags;
    }

    public function on(string $projectId): array
    {
        if (!\array_key_exists($projectId, $this->read)) {
            $this->of([$projectId]);
        }

        return $this->read[$projectId] ?? [];
    }

    public function all(): array
    {
        return array_map(static fn (TagView $view): array => $view->toArray(), $this->tags->all());
    }

    public function changed(array $current, ?array $ids, ?array $names, array $add, array $remove): array
    {
        return $this->tags->changed($current, new TagChange($ids, $names, $add, $remove));
    }

    public function set(string $projectId, array $tagIds): void
    {
        $this->tags->set(ProjectTagTarget::KIND, $projectId, $tagIds);
        unset($this->read[$projectId]);
    }

    public function filter(string $alias): array
    {
        $relation = $this->tags->relation(ProjectTagTarget::KIND, $alias);
        // The name is read on the tag's alias, whose id the filter compares.
        $tag = strstr((string) $relation->name, '.', true);
        if (false === $tag || null === $relation->within) {
            throw new \LogicException('The relation of tags reads their names in their rows.');
        }

        return [$relation->within, $tag.'.id'];
    }

    public function matching(array $values): array
    {
        return $this->tags->matching($values);
    }

    public function panel(string $projectId, string $return): array
    {
        // A guest sees the tags of a project shared with them, but changes none: only the staff change a project (WorkVisibility::canManage()).
        $canTag = $this->staff->isStaff();

        return [
            'kind' => ProjectTagTarget::KIND,
            'id' => $projectId,
            'tags' => $this->on($projectId),
            'options' => $canTag ? array_map(static fn (TagView $view): array => ['value' => $view->id, 'label' => $view->name, 'tone' => $view->colour], $this->tags->all()) : [],
            'canTag' => $canTag,
            'canCreate' => $canTag,
            'return' => $return,
        ];
    }

    public function pickerUrl(): string
    {
        return $this->urls->generate(Tags::PICK_ROUTE);
    }

    public function historyChange(string $entityClass, array $changes): ?array
    {
        return $this->tags->historyChange($entityClass, $changes);
    }

    public function reset(): void
    {
        $this->read = [];
    }
}
