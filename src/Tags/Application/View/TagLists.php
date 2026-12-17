<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Tags\Application\View;

use Foresi\Shared\Application\View\Condition;
use Foresi\Shared\Application\View\DefaultView;
use Foresi\Shared\Application\View\Field;
use Foresi\Shared\Application\View\FieldType;
use Foresi\Shared\Application\View\ListDefinition;
use Foresi\Shared\Application\View\ListDefinitionSource;
use Foresi\Shared\Application\View\ListFields;
use Foresi\Shared\Application\View\ViewFilter;

/**
 * The tags of the firm on Settings → Tags as a list with views
 * (docs/design/list-pages.md, rule 8): All, and Trash.
 */
final class TagLists implements ListDefinitionSource
{
    public const string KEY = 'tags.tags';
    public const string NAME = 'name';
    public const string RECORDS = 'records';
    public const string TRASHED = 'trashed';
    /** The slug of the trash view. */
    public const string TRASH = 'trash';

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
            new Field(self::NAME, FieldType::Text, 'tags.field.name'),
            new Field(self::RECORDS, FieldType::Number, 'tags.column.records'),
            new Field(self::TRASHED, FieldType::Boolean, 'tags.field.trashed'),
        ]), [
            new DefaultView(ListDefinition::ALL, 'tags.tab.all', showCount: false, position: 0),
            new DefaultView(self::TRASH, 'tags.tab.trash', ViewFilter::all(new Condition(self::TRASHED, 'is', true)), position: 1),
        ]);
    }
}
