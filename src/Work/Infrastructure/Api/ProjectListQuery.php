<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Work\Infrastructure\Api;

use Foresi\Shared\Application\View\Condition;
use Foresi\Shared\Application\View\ViewFilter;
use Foresi\Work\Application\ProjectSliceFilter;
use Foresi\Work\Application\ProjectTags;
use Foresi\Work\Application\View\ProjectLists;
use Symfony\Component\Serializer\Attribute\SerializedName;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * The query string of GET /api/v1/projects. Every parameter narrows the list; the tags
 * are a condition of the list's field, so they mean what its filter means.
 */
final readonly class ProjectListQuery
{
    /** No tag has this id: what a filter by tags names when it names none that exists. */
    private const string NO_TAG = '00000000-0000-0000-0000-000000000000';

    public function __construct(
        public string $q = '',
        public bool $archived = false,
        #[SerializedName('client_id')]
        public ?string $clientId = null,
        #[Assert\Range(min: 1, max: 100)]
        public int $limit = 25,
        public ?string $cursor = null,
        // A saved view of the list work.projects: its id or system key, such as "work.projects.archived".
        public ?string $view = null,
        public ?string $filter = null,
        // Tags, comma separated, each an id or a name whatever its case: a project with any of them.
        public ?string $tag = null,
    ) {
    }

    /**
     * @param ViewFilter|null $view the conditions of the view and the filter applied
     */
    public function filter(?ViewFilter $view = null, ?ProjectTags $tags = null): ProjectSliceFilter
    {
        $values = $this->tags();
        if (null !== $values && $tags instanceof ProjectTags) {
            // A filter that names no tag there is finds nothing, as no project carries it.
            $ids = $tags->matching($values);
            $view = ($view ?? new ViewFilter())->with(new Condition(ProjectLists::TAGS, 'is_any_of', [] === $ids ? [self::NO_TAG] : $ids));
        }

        return new ProjectSliceFilter(trim($this->q), $this->archived, $this->clientId, $view);
    }

    /**
     * The tags the filter names, each trimmed; null for none.
     *
     * @return non-empty-list<string>|null
     */
    public function tags(): ?array
    {
        $values = array_values(array_filter(array_map(trim(...), explode(',', $this->tag ?? '')), static fn (string $value): bool => '' !== $value));

        return [] === $values ? null : $values;
    }
}
