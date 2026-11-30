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
 * The projects shared with a guest, on their start page, as a list with views
 * (docs/design/list-pages.md, rule 8). Its one shipped view is All, by name.
 */
final class SharedProjectLists implements ListDefinitionSource
{
    public const string KEY = 'work.shared_projects';
    public const string NAME = 'name';
    public const string SHARED = 'shared';
    public const string OPEN = 'open';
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
            new Field(self::NAME, FieldType::Text, 'work.projects.column.name'),
            new Field(self::SHARED, FieldType::Text, 'shared_with_me.column.shared'),
            new Field(self::OPEN, FieldType::Number, 'work.projects.column.open'),
            new Field(self::DUE, FieldType::Date, 'work.projects.column.due'),
        ]), [new DefaultView(ListDefinition::ALL, 'shared_with_me.view_all', showCount: false, position: 0)]);
    }
}
