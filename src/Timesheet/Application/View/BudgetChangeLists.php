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
 * The changes of a project's time budget on its Budget tab as a list with views
 * (docs/design/list-pages.md, rule 10): one list for every project, the project the context of
 * its rows. Its one shipped view is All, every change, the latest first.
 */
final class BudgetChangeLists implements ListDefinitionSource
{
    public const string KEY = 'timesheet.budget_changes';
    public const string EFFECTIVE_ON = 'effective_on';
    public const string NOTE = 'note';
    public const string FROM_ACTIVITY = 'from_activity';
    public const string AUTHOR = 'author';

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
        return $this->list ??= new ListDefinition(self::KEY, $this->fields->of(self::KEY, [
            new Field(self::EFFECTIVE_ON, FieldType::Date, 'timesheet.budget.column.effective_on'),
            new Field(self::NOTE, FieldType::Text, 'timesheet.budget.column.note'),
            new Field(self::FROM_ACTIVITY, FieldType::Boolean, 'timesheet.budget.field.from_activity'),
            new Field(self::AUTHOR, FieldType::Text, 'timesheet.budget.column.author'),
        ]), [new DefaultView(ListDefinition::ALL, 'timesheet.budget.view_all', showCount: false, position: 0)]);
    }
}
