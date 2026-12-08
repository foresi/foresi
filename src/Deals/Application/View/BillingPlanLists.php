<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Deals\Application\View;

use Foresi\Deals\Application\BillingEntryView;
use Foresi\Deals\Domain\BillingEntryKind;
use Foresi\Shared\Application\View\DefaultView;
use Foresi\Shared\Application\View\Field;
use Foresi\Shared\Application\View\FieldType;
use Foresi\Shared\Application\View\ListDefinition;
use Foresi\Shared\Application\View\ListDefinitionSource;
use Foresi\Shared\Application\View\ListFields;

/**
 * The billing plan of a deal on its page as a list with views (docs/design/list-pages.md,
 * rule 10): one list for every deal, the deal the context of its rows. Its one shipped view is
 * All, every planned invoice in the plan's order.
 */
final class BillingPlanLists implements ListDefinitionSource
{
    public const string KEY = 'deals.billing_plan';
    public const string TEXT = 'text';
    public const string KIND = 'kind';
    public const string EXPECTED = 'expected';
    public const string STATE = 'state';
    public const array STATES = [BillingEntryView::PLANNED, BillingEntryView::OVERDUE, BillingEntryView::INVOICED];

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
        $kinds = BillingEntryKind::values();

        return $this->list[$this->fields->audience()] ??= new ListDefinition(self::KEY, $this->fields->of(self::KEY, [
            new Field(self::TEXT, FieldType::Text, 'deals.billing.column.text'),
            new Field(self::KIND, FieldType::Enum, 'deals.billing.column.kind', options: $kinds, optionLabels: array_combine($kinds, array_map(static fn (string $kind): string => 'deals.billing.kind.'.$kind, $kinds))),
            new Field(self::EXPECTED, FieldType::Date, 'deals.billing.column.expected_on'),
            new Field(self::STATE, FieldType::Enum, 'deals.billing.column.state', options: self::STATES, optionLabels: array_combine(self::STATES, array_map(static fn (string $state): string => 'deals.billing.state.'.$state, self::STATES))),
        ]), [new DefaultView(ListDefinition::ALL, 'deals.billing.tab.all', showCount: false, position: 0)]);
    }
}
