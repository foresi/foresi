<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Idoklad\Application\View;

use Foresi\Shared\Application\View\DefaultView;
use Foresi\Shared\Application\View\Field;
use Foresi\Shared\Application\View\FieldType;
use Foresi\Shared\Application\View\ListDefinition;
use Foresi\Shared\Application\View\ListDefinitionSource;
use Foresi\Shared\Application\View\ListFields;

/**
 * The lists the latest pull of iDoklad read as a list with views (docs/design/list-pages.md,
 * rule 8). Its one shipped view is All.
 */
final class IdokladPullLists implements ListDefinitionSource
{
    public const string KEY = 'idoklad.latest_pull';
    public const string LIST = 'list';
    public const string RECORDS = 'records';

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
            new Field(self::LIST, FieldType::Text, 'idoklad.pull.column.list'),
            new Field(self::RECORDS, FieldType::Number, 'idoklad.pull.column.records'),
        ]), [new DefaultView(ListDefinition::ALL, 'idoklad.list.all', showCount: false, position: 0)]);
    }
}
