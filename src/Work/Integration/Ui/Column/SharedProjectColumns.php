<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Work\Integration\Ui\Column;

use Foresi\Shared\Domain\View\AttributeType;
use Foresi\Ui\Contract\Attribute;
use Foresi\Ui\Contract\DataSource;
use Foresi\Work\Application\ProjectTags;
use Foresi\Work\Application\SharedProject;
use Foresi\Work\Application\View\SharedProjectLists;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * The columns of the projects shared with a guest, those their start page always showed: the name,
 * what of it is shared, the open tasks and the next due date; where the Tags module is installed,
 * its tags as badges too, which the page read for its rows (ProjectTags::of()), to see and not change.
 */
final readonly class SharedProjectColumns implements DataSource
{
    public const string LIST = SharedProjectLists::KEY;

    public function __construct(private TranslatorInterface $translator, private ?ProjectTags $tags = null)
    {
    }

    /**
     * Reads the tags of the projects at once, for the column's cells.
     *
     * @param list<SharedProject> $projects
     */
    public function prime(array $projects): void
    {
        if ([] !== $projects) {
            $this->tags?->of(array_map(static fn (SharedProject $shared): string => $shared->project->id, $projects));
        }
    }

    /**
     * What of the project is shared: its sections, or all of it.
     */
    public function shared(SharedProject $shared): string
    {
        return [] === $shared->sections ? $this->translator->trans('shared_with_me.whole_project') : implode(', ', $shared->sections);
    }

    public function attributes(string $list): iterable
    {
        if (self::LIST !== $list) {
            return [];
        }
        $name = static fn (SharedProject $shared): string => $shared->project->name;
        $due = fn (SharedProject $shared): ?string => $shared->project->nearestDue?->format($this->translator->trans('format.date'));

        return [
            new Attribute('name', 'work.projects.column.name', AttributeType::Text, $name, defaultVisible: true, defaultPosition: 10, cell: $name, locked: true, truncate: true),
            new Attribute('shared', 'shared_with_me.column.shared', AttributeType::Text, $this->shared(...), defaultVisible: true, defaultPosition: 20, cell: $this->shared(...), phone: false, truncate: true),
            new Attribute('open', 'work.projects.column.open', AttributeType::Number, static fn (SharedProject $shared): int => $shared->project->openTasks, defaultVisible: true, defaultPosition: 30, cell: static fn (SharedProject $shared): string => (string) $shared->project->openTasks),
            new Attribute('due', 'work.projects.column.due', AttributeType::Date, static fn (SharedProject $shared): ?\DateTimeImmutable => $shared->project->nearestDue, defaultVisible: true, defaultPosition: 40, cell: $due, phone: false),
            ...$this->tagsColumn(),
        ];
    }

    /**
     * @return list<Attribute>
     */
    private function tagsColumn(): array
    {
        $tags = $this->tags;
        if (!$tags instanceof ProjectTags) {
            return [];
        }

        return [new Attribute(
            'tags',
            'work.projects.column.tags',
            AttributeType::Text,
            static fn (SharedProject $shared): string => implode(', ', array_column($tags->on($shared->project->id), 'name')),
            defaultVisible: true,
            defaultPosition: 50,
            cell: static function (SharedProject $shared) use ($tags): ?array {
                $on = $tags->on($shared->project->id);

                return [] === $on ? null : ['badges' => array_map(static fn (array $tag): array => ['label' => $tag['name'], 'tone' => $tag['colour']], $on)];
            },
            phone: false,
            wide: true,
        )];
    }
}
