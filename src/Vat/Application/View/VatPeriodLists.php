<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Vat\Application\View;

use Foresi\Shared\Application\View\DefaultView;
use Foresi\Shared\Application\View\Field;
use Foresi\Shared\Application\View\FieldType;
use Foresi\Shared\Application\View\ListDefinition;
use Foresi\Shared\Application\View\ListDefinitionSource;
use Foresi\Shared\Application\View\ListFields;
use Foresi\Vat\Application\PeriodState;

/**
 * The VAT periods of a year as a list with views (docs/design/list-pages.md, rule 8): one list
 * whatever the year, which is the context of its rows. Its one shipped view is All, the oldest
 * period first.
 */
final class VatPeriodLists implements ListDefinitionSource
{
    public const string KEY = 'vat.periods';
    public const string STATE = 'state';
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
        $states = array_column(PeriodState::cases(), 'value');

        return $this->list[$this->fields->audience()] ??= new ListDefinition(self::KEY, $this->fields->of(self::KEY, [
            new Field(self::STATE, FieldType::Enum, 'vat.page.column.state', options: $states, optionLabels: array_combine($states, array_map(static fn (string $state): string => 'vat.page.state.'.$state, $states))),
            new Field(self::DUE, FieldType::Date, 'vat.page.column.due'),
        ]), [new DefaultView(ListDefinition::ALL, 'vat.list.all', showCount: false, position: 0)]);
    }
}
