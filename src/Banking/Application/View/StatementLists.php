<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Banking\Application\View;

use Foresi\Shared\Application\View\DefaultView;
use Foresi\Shared\Application\View\Field;
use Foresi\Shared\Application\View\FieldType;
use Foresi\Shared\Application\View\ListDefinition;
use Foresi\Shared\Application\View\ListDefinitionSource;
use Foresi\Shared\Application\View\ListFields;

/**
 * The bank statements as a list with views (docs/design/list-pages.md, rule 8): one list whose
 * rows the page groups into a table per account and source. Its one shipped view is All.
 */
final class StatementLists implements ListDefinitionSource
{
    public const string KEY = 'banking.statements';
    public const string NUMBER = 'number';
    public const string ACCOUNT = 'account';
    public const string SOURCE = 'source';
    public const string PERIOD_END = 'period_end';
    public const string GAP = 'gap';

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
            new Field(self::NUMBER, FieldType::Text, 'bank.statement.column.number'),
            new Field(self::ACCOUNT, FieldType::Text, 'bank.movement.list.account'),
            new Field(self::SOURCE, FieldType::Text, 'bank.statement.field.source'),
            new Field(self::PERIOD_END, FieldType::Date, 'bank.statement.field.period_end'),
            new Field(self::GAP, FieldType::Boolean, 'bank.statement.field.gap'),
        ]), [new DefaultView(ListDefinition::ALL, 'bank.statement.view.all', showCount: false, position: 0)]);
    }
}
