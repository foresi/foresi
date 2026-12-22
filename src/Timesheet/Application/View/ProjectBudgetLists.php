<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Timesheet\Application\View;

use Foresi\Shared\Application\View\Condition;
use Foresi\Shared\Application\View\DefaultView;
use Foresi\Shared\Application\View\Field;
use Foresi\Shared\Application\View\FieldType;
use Foresi\Shared\Application\View\ListDefinition;
use Foresi\Shared\Application\View\ListDefinitionSource;
use Foresi\Shared\Application\View\ListFields;
use Foresi\Shared\Application\View\ViewFilter;

/**
 * The budgets of the projects as a list with views (docs/design/list-pages.md, ADR 0067):
 * All (the projects not archived, as the archived ones show only while a filter names them),
 * Over budget and Archived, as Harvest's Project Budget report lists active projects and
 * Projects lists archived ones apart.
 */
final class ProjectBudgetLists implements ListDefinitionSource
{
    public const string KEY = 'timesheet.project_budgets';
    public const string PROJECT = 'project';
    public const string CLIENT = 'client';
    public const string LEFT = 'left';
    public const string OVER = 'over';
    public const string ARCHIVED = 'archived';
    public const string OVER_VIEW = 'over_budget';
    public const string ARCHIVED_VIEW = 'archived';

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
            new Field(self::PROJECT, FieldType::Text, 'timesheet.budgets.column.project'),
            new Field(self::CLIENT, FieldType::Text, 'timesheet.budgets.column.client'),
            new Field(self::LEFT, FieldType::Number, 'timesheet.budgets.column.left'),
            new Field(self::OVER, FieldType::Boolean, 'timesheet.budgets.field.over'),
            new Field(self::ARCHIVED, FieldType::Boolean, 'timesheet.budgets.field.archived'),
        ]), [
            new DefaultView(ListDefinition::ALL, 'timesheet.budgets.view.all', showCount: false, position: 0),
            new DefaultView(self::OVER_VIEW, 'timesheet.budgets.view.over', ViewFilter::all(new Condition(self::OVER, 'is', true)), showCount: true, position: 1),
            new DefaultView(self::ARCHIVED_VIEW, 'timesheet.budgets.view.archived', ViewFilter::all(new Condition(self::ARCHIVED, 'is', true)), showCount: false, position: 2),
        ], [self::CLIENT]);
    }
}
