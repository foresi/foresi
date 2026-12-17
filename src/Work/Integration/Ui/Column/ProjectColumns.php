<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Work\Integration\Ui\Column;

use Foresi\Shared\Domain\View\AttributeType;
use Foresi\Ui\Contract\Attribute;
use Foresi\Ui\Contract\DataSource;
use Foresi\Work\Application\ProjectOrder;
use Foresi\Work\Application\ProjectTags;
use Foresi\Work\Application\View\ProjectLists;
use Foresi\Work\Infrastructure\Column\ProjectIndexRow;

/**
 * The columns of the projects index; each cell renders one ProjectIndexRow. The name
 * leads and stays. The server sorts by the name, a count or the next due date
 * (ProjectOrder); a count that counts any task opens them in the list of all tasks.
 * The client's column is Work's Contacts integration's (ProjectClientColumns). Where the
 * Tags module is installed, the tags show as badges, which the index read for its rows
 * (ProjectTags::of()).
 */
final readonly class ProjectColumns implements DataSource
{
    public const string LIST = ProjectLists::KEY;

    public function __construct(private ?ProjectTags $tags = null)
    {
    }

    public function attributes(string $list): iterable
    {
        if (self::LIST !== $list) {
            return [];
        }
        $label = static fn (string $key): string => 'work.projects.column.'.$key;

        return [
            new Attribute('name', $label('name'), AttributeType::Text, static fn (ProjectIndexRow $row): string => $row->name, sort: 'p.name', defaultVisible: true, defaultPosition: 10, cell: static fn (ProjectIndexRow $row): string => $row->name, locked: true, truncate: true, filterable: true),
            new Attribute('open', $label('open'), AttributeType::Number, static fn (ProjectIndexRow $row): int => $row->openTasks, sort: ProjectOrder::OPEN, defaultVisible: true, defaultPosition: 30, cell: static fn (ProjectIndexRow $row): string|array => self::count($row->openTasks, $row->openHref)),
            new Attribute('overdue', $label('overdue'), AttributeType::Number, static fn (ProjectIndexRow $row): int => $row->overdueTasks, sort: ProjectOrder::OVERDUE, defaultVisible: true, defaultPosition: 32, cell: static fn (ProjectIndexRow $row): string|array => self::count($row->overdueTasks, $row->overdueHref)),
            new Attribute('unassigned', $label('unassigned'), AttributeType::Number, static fn (ProjectIndexRow $row): int => $row->unassignedTasks, sort: ProjectOrder::UNASSIGNED, defaultVisible: true, defaultPosition: 34, cell: static fn (ProjectIndexRow $row): string|array => self::count($row->unassignedTasks, $row->unassignedHref), phone: false),
            new Attribute('due', $label('due'), AttributeType::Text, static fn (ProjectIndexRow $row): ?string => $row->due, sort: ProjectOrder::DUE, defaultVisible: true, defaultPosition: 40, cell: static fn (ProjectIndexRow $row): ?string => $row->due, phone: false),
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
            static fn (ProjectIndexRow $row): string => implode(', ', array_column($tags->on($row->id), 'name')),
            defaultVisible: true,
            defaultPosition: 50,
            cell: static function (ProjectIndexRow $row) use ($tags): ?array {
                $on = $tags->on($row->id);

                return [] === $on ? null : ['badges' => array_map(static fn (array $tag): array => ['label' => $tag['name'], 'tone' => $tag['colour']], $on)];
            },
            phone: false,
            wide: true,
        )];
    }

    /**
     * A count as a chip that opens the tasks it counts, or as a number when there is nothing to open.
     *
     * @return string|array{links: list<array{text: string, href: string}>}
     */
    private static function count(int $count, ?string $href): string|array
    {
        return 0 === $count || null === $href ? (string) $count : ['links' => [['text' => (string) $count, 'href' => $href]]];
    }
}
