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
 * The tasks shared with a guest on their own, on their start page, as a list with views
 * (docs/design/list-pages.md, rule 8): one list whose rows the page groups into a table per
 * project. Its one shipped view is All.
 */
final class SharedTaskLists implements ListDefinitionSource
{
    public const string KEY = 'work.shared_tasks';
    public const string TITLE = 'title';
    public const string PROJECT = 'project';
    public const string STATUS = 'status';
    public const string DUE = 'due';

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
            new Field(self::PROJECT, FieldType::Text, 'work.task.field.project'),
            new Field(self::STATUS, FieldType::Text, 'work.task.field.status'),
            new Field(self::DUE, FieldType::Date, 'work.task.field.due_on'),
        ]), [new DefaultView(ListDefinition::ALL, 'shared_with_me.view_all', showCount: false, position: 0)]);
    }
}
