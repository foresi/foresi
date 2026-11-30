<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Work\Infrastructure\Column;

use Foresi\Shared\Domain\View\AttributeType;
use Foresi\Ui\Contract\Attribute;
use Foresi\Ui\Contract\DataSource;
use Foresi\Work\Application\SharedProject;
use Foresi\Work\Application\View\SharedProjectLists;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * The columns of the projects shared with a guest, those their start page always showed: the name,
 * what of it is shared, the open tasks and the next due date.
 */
final readonly class SharedProjectColumns implements DataSource
{
    public const string LIST = SharedProjectLists::KEY;

    public function __construct(private TranslatorInterface $translator)
    {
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
        ];
    }
}
