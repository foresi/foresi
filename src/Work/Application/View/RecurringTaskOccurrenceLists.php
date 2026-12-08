<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Work\Application\View;

use Foresi\Shared\Application\View\DefaultView;
use Foresi\Shared\Application\View\Field;
use Foresi\Shared\Application\View\FieldType;
use Foresi\Shared\Application\View\ListDefinition;
use Foresi\Shared\Application\View\ListDefinitionSource;
use Foresi\Shared\Application\View\ListFields;

/**
 * The next tasks of a recurring task on its page as a list with views (docs/design/list-pages.md,
 * rule 10): one list for every recurring task, the recurring task the context of its rows. Its one
 * shipped view is All, every next date in its order.
 */
final class RecurringTaskOccurrenceLists implements ListDefinitionSource
{
    public const string KEY = 'work.recurring_task_occurrences';
    public const string ON = 'on';
    public const string TITLE = 'title';
    public const string CREATED = 'created';
    public const string DUE = 'due';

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
            new Field(self::ON, FieldType::Date, 'work.recurring.column.on'),
            new Field(self::TITLE, FieldType::Text, 'work.recurring.column.title'),
            new Field(self::CREATED, FieldType::Date, 'work.recurring.column.created'),
            new Field(self::DUE, FieldType::Date, 'work.recurring.column.due'),
        ]), [new DefaultView(ListDefinition::ALL, 'work.recurring.tab.all', showCount: false, position: 0)]);
    }
}
