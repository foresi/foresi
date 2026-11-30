<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\CashFlow\Application\View;

use Foresi\CashFlow\Contract\FlowCategory;
use Foresi\Shared\Application\View\DefaultView;
use Foresi\Shared\Application\View\Field;
use Foresi\Shared\Application\View\FieldType;
use Foresi\Shared\Application\View\ListDefinition;
use Foresi\Shared\Application\View\ListDefinitionSource;
use Foresi\Shared\Application\View\ListFields;

/**
 * The planned items as a list with views (docs/design/list-pages.md, rule 8): one list for
 * Planned income and Planned costs, the direction the context of its rows. Its one shipped view
 * is All, the next occurrence first.
 */
final class PlannedItemLists implements ListDefinitionSource
{
    public const string KEY = 'cash_flow.planned_items';
    public const string NAME = 'name';
    public const string COUNTERPARTY = 'counterparty';
    public const string CATEGORY = 'category';
    public const string NEXT = 'next';
    public const string INCLUDED = 'included';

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
        $categories = array_column(FlowCategory::cases(), 'value');

        return $this->list[$this->fields->audience()] ??= new ListDefinition(self::KEY, $this->fields->of(self::KEY, [
            new Field(self::NAME, FieldType::Text, 'cash_flow.planned.column.name'),
            new Field(self::COUNTERPARTY, FieldType::Text, 'cash_flow.planned.field.counterparty'),
            new Field(self::CATEGORY, FieldType::Enum, 'cash_flow.planned.column.category', options: $categories, optionLabels: array_combine($categories, array_map(static fn (string $category): string => 'cash_flow.category.'.$category, $categories))),
            new Field(self::NEXT, FieldType::Date, 'cash_flow.planned.column.next'),
            new Field(self::INCLUDED, FieldType::Boolean, 'cash_flow.planned.column.included'),
        ]), [new DefaultView(ListDefinition::ALL, 'cash_flow.planned.tab.all', showCount: false, position: 0)]);
    }
}
