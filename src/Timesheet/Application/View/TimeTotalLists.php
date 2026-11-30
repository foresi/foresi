<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Timesheet\Application\View;

use Foresi\Shared\Application\View\DefaultView;
use Foresi\Shared\Application\View\Field;
use Foresi\Shared\Application\View\FieldType;
use Foresi\Shared\Application\View\ListDefinition;
use Foresi\Shared\Application\View\ListDefinitionSource;
use Foresi\Shared\Application\View\ListFields;

/**
 * The totals of the time report as a list with views (docs/design/list-pages.md, rule 8), beside
 * the entries, whose filter they add up: one list whatever they add up by, which is the context of
 * its rows. Its one shipped view is All.
 */
final class TimeTotalLists implements ListDefinitionSource
{
    public const string KEY = 'timesheet.time_totals';
    public const string NAME = 'name';
    public const string ENTRIES = 'entries';

    /** @var array<string, ListDefinition> by the audience of the fields (ListFields::audience()) */
    private array $list = [];

    public function __construct(private readonly ListFields $fields)
    {
    }

    public function lists(): iterable
    {
        yield $this->list();
    }

    public function list(): ListDefinition
    {
        return $this->list[$this->fields->audience()] ??= new ListDefinition(self::KEY, $this->fields->of(self::KEY, [
            new Field(self::NAME, FieldType::Text, 'timesheet.time.report.field.name'),
            new Field(self::ENTRIES, FieldType::Number, 'timesheet.time.report.entries'),
        ]), [new DefaultView(ListDefinition::ALL, 'timesheet.time.report.view.all', showCount: false, position: 0)]);
    }
}
