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
 * The subtasks of a task on its page as a list with views (docs/design/list-pages.md, rule 10):
 * one list for every task, the task the context of its rows. Its one shipped view is All, every
 * subtask in its order.
 */
final class SubtaskLists implements ListDefinitionSource
{
    public const string KEY = 'work.subtasks';
    public const string TITLE = 'title';
    public const string DONE = 'done';
    public const string RESPONSIBLE = 'responsible';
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
            new Field(self::TITLE, FieldType::Text, 'work.task.field.title'),
            new Field(self::DONE, FieldType::Boolean, 'work.task.field.done'),
            new Field(self::RESPONSIBLE, FieldType::Text, 'work.task.field.responsible'),
            new Field(self::DUE, FieldType::Date, 'work.task.field.due_on'),
        ]), [new DefaultView(ListDefinition::ALL, 'work.task.subtask_tab.all', showCount: false, position: 0)]);
    }
}
