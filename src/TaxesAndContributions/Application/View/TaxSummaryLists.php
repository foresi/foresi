<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\TaxesAndContributions\Application\View;

use Foresi\Shared\Application\View\DefaultView;
use Foresi\Shared\Application\View\Field;
use Foresi\Shared\Application\View\FieldType;
use Foresi\Shared\Application\View\ListDefinition;
use Foresi\Shared\Application\View\ListDefinitionSource;
use Foresi\Shared\Application\View\ListFields;

/**
 * What the owner keeps as a list with views (docs/design/list-pages.md, rule 11): one row a figure,
 * whatever the year, which is the context of its rows. A filter keeps some of the figures; the levies
 * and what the owner keeps then add up those kept. Its one shipped view is All.
 */
final class TaxSummaryLists implements ListDefinitionSource
{
    public const string KEY = 'taxes.summary';
    public const string ROW = 'row';

    /** The figures a filter keeps or leaves out, in their order; the levies and the take-home add them up. */
    public const array ROWS = ['income', 'costs', 'social', 'health', 'sickness', 'income_tax', 'flat_rate', 'child_bonus'];

    /** The figures that make up the levies. */
    public const array LEVIES = ['social', 'health', 'sickness', 'income_tax', 'flat_rate'];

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
            new Field(self::ROW, FieldType::Enum, 'taxes.list.row', options: self::ROWS, optionLabels: array_combine(self::ROWS, array_map(static fn (string $row): string => 'taxes.page.row.'.$row, self::ROWS))),
        ]), [new DefaultView(ListDefinition::ALL, 'taxes.list.all', showCount: false, position: 0)]);
    }
}
