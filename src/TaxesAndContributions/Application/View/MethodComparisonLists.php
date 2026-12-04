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
 * The expense methods side by side as a list with views (docs/design/list-pages.md, rule 11): one
 * row a figure, one column a method. Its one shipped view is All.
 */
final class MethodComparisonLists implements ListDefinitionSource
{
    public const string KEY = 'taxes.comparison';
    public const string ROW = 'row';

    /** The figures compared, in their order. */
    public const array ROWS = ['profit', 'levies', 'take_home'];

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
