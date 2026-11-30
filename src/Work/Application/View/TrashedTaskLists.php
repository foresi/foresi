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
 * The tasks in the trash of a project as a list with views (docs/design/list-pages.md, rule 10):
 * one list for every project, the project the context of its rows. Its one shipped view is All,
 * the task deleted last first.
 */
final class TrashedTaskLists implements ListDefinitionSource
{
    public const string KEY = 'work.trashed_tasks';
    public const string TITLE = 'title';
    public const string PARENT = 'parent';
    public const string DELETED_BY = 'deleted_by';
    public const string DELETED_AT = 'deleted_at';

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
            new Field(self::TITLE, FieldType::Text, 'work.task.field.title'),
            new Field(self::PARENT, FieldType::Text, 'work.trash.column.parent'),
            new Field(self::DELETED_BY, FieldType::Text, 'work.trash.column.deleted_by'),
            new Field(self::DELETED_AT, FieldType::Date, 'work.trash.column.deleted_at'),
        ]), [new DefaultView(ListDefinition::ALL, 'work.trash.view_all', showCount: false, position: 0)]);
    }
}
