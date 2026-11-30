<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Idoklad\Application\View;

use Foresi\Idoklad\Domain\ImportOutcome;
use Foresi\Shared\Application\View\DefaultView;
use Foresi\Shared\Application\View\Field;
use Foresi\Shared\Application\View\FieldType;
use Foresi\Shared\Application\View\ListDefinition;
use Foresi\Shared\Application\View\ListDefinitionSource;
use Foresi\Shared\Application\View\ListFields;

/**
 * The sections of the report of a check or a run as a list with views (docs/design/list-pages.md,
 * rule 10): one list for every report, the report the context of its rows. Its one shipped view
 * is All.
 */
final class IdokladStageLists implements ListDefinitionSource
{
    public const string KEY = 'idoklad.report_stages';
    public const string STAGE = 'stage';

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
            new Field(self::STAGE, FieldType::Text, 'idoklad.report.column.stage'),
            // How many records of the section ended so.
            ...array_map(static fn (ImportOutcome $outcome): Field => new Field($outcome->value, FieldType::Number, 'idoklad.outcome.'.$outcome->value), ImportOutcome::cases()),
        ]), [new DefaultView(ListDefinition::ALL, 'idoklad.list.all', showCount: false, position: 0)]);
    }
}
