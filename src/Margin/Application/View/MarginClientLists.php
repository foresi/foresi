<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Margin\Application\View;

use Foresi\Margin\Application\MarginRowView;
use Foresi\Shared\Application\View\DefaultView;
use Foresi\Shared\Application\View\Field;
use Foresi\Shared\Application\View\FieldType;
use Foresi\Shared\Application\View\ListDefinition;
use Foresi\Shared\Application\View\ListDefinitionSource;
use Foresi\Shared\Application\View\ListFields;

/**
 * The margin per client and month as a list with views (docs/design/list-pages.md, rule 11): one
 * list whatever the months, which are the context of its columns. Its one shipped view is All.
 */
final class MarginClientLists implements ListDefinitionSource
{
    public const string KEY = 'margin.clients';
    public const string CLIENT = 'client';
    public const string KIND = 'kind';
    public const string LINE = 'line';

    public const string REVENUE = 'revenue';
    public const string COSTS = 'costs';
    public const string MARGIN = 'margin';
    /** The lines of a client, in their order. */
    public const array LINES = [self::REVENUE, self::COSTS, self::MARGIN];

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
        $kinds = ['client' => 'margin.list.clients', MarginRowView::OWN => 'margin.screen.own', MarginRowView::UNASSIGNED => 'margin.table.unassigned'];

        return $this->list[$this->fields->audience()] ??= new ListDefinition(self::KEY, $this->fields->of(self::KEY, [
            new Field(self::CLIENT, FieldType::Text, 'margin.screen.client'),
            new Field(self::KIND, FieldType::Enum, 'margin.list.kind', options: array_keys($kinds), optionLabels: $kinds),
            new Field(self::LINE, FieldType::Enum, 'margin.list.line', options: self::LINES, optionLabels: array_combine(self::LINES, array_map(static fn (string $line): string => 'margin.table.line.'.$line, self::LINES))),
        ]), [new DefaultView(ListDefinition::ALL, 'margin.list.all', showCount: false, position: 0)]);
    }
}
