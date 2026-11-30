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
 * The documents by year of the report of a check or a run as a list with views
 * (docs/design/list-pages.md, rule 10): one list for every report, the report the context of its
 * rows. Its one shipped view is All, the latest year first.
 */
final class IdokladYearLists implements ListDefinitionSource
{
    public const string KEY = 'idoklad.report_years';
    public const string YEAR = 'year';
    public const string DIFFERS = 'differs';
    public const string UNEXPLAINED = 'unexplained';
    public const string FOREIGN = 'foreign';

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
            new Field(self::YEAR, FieldType::Text, 'idoklad.report.column.year'),
            new Field(self::DIFFERS, FieldType::Boolean, 'idoklad.report.field.differs'),
            new Field(self::UNEXPLAINED, FieldType::Number, 'idoklad.report.column.unexplained'),
            new Field(self::FOREIGN, FieldType::Number, 'idoklad.report.column.foreign'),
        ]), [new DefaultView(ListDefinition::ALL, 'idoklad.list.all', showCount: false, position: 0)]);
    }
}
