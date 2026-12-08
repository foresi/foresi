<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Meetings\Application\View;

use Foresi\Meetings\Domain\SeriesVisibility;
use Foresi\Shared\Application\View\Condition;
use Foresi\Shared\Application\View\DefaultView;
use Foresi\Shared\Application\View\Field;
use Foresi\Shared\Application\View\FieldType;
use Foresi\Shared\Application\View\ListDefinition;
use Foresi\Shared\Application\View\ListDefinitionSource;
use Foresi\Shared\Application\View\ListFields;
use Foresi\Shared\Application\View\ViewFilter;

/**
 * The meeting series as a list with views (docs/design/list-pages.md, rule 8), the views the
 * page always had as tabs: Active, the series not archived, which is All, and Archived. The list
 * leaves out the archived series unless a condition asks for them.
 */
final class SeriesLists implements ListDefinitionSource
{
    public const string KEY = 'meetings.series';
    public const string NAME = 'name';
    public const string VISIBILITY = 'visibility';
    public const string MEETINGS = 'meetings';
    public const string LAST = 'last';
    public const string ARCHIVED = 'archived';

    private ?ListDefinition $list = null;

    public function __construct(private readonly ListFields $fields)
    {
    }

    public function lists(): iterable
    {
        yield $this->list();
    }

    public function list(): ListDefinition
    {
        $visibilities = array_map(static fn (SeriesVisibility $visibility): string => $visibility->value, SeriesVisibility::cases());

        return $this->list ??= new ListDefinition(self::KEY, $this->fields->of(self::KEY, [
            new Field(self::NAME, FieldType::Text, 'meetings.series.column.name'),
            new Field(self::VISIBILITY, FieldType::Enum, 'meetings.series.column.visibility', options: $visibilities, optionLabels: array_combine($visibilities, array_map(static fn (string $visibility): string => 'meetings.series.visibility.'.$visibility, $visibilities))),
            new Field(self::MEETINGS, FieldType::Number, 'meetings.series.column.meetings'),
            new Field(self::LAST, FieldType::Date, 'meetings.series.column.last'),
            new Field(self::ARCHIVED, FieldType::Boolean, 'meetings.series.tab.archived'),
        ]), [
            new DefaultView(ListDefinition::ALL, 'meetings.series.tab.active', showCount: false, position: 0),
            new DefaultView(self::ARCHIVED, 'meetings.series.tab.archived', ViewFilter::all(new Condition(self::ARCHIVED, 'is', true)), showCount: false, position: 1),
        ]);
    }
}
