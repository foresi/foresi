<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\TaxesAndContributions\Application\View;

use Foresi\Shared\Application\View\Condition;
use Foresi\Shared\Application\View\DefaultView;
use Foresi\Shared\Application\View\Field;
use Foresi\Shared\Application\View\FieldType;
use Foresi\Shared\Application\View\ListDefinition;
use Foresi\Shared\Application\View\ListDefinitionSource;
use Foresi\Shared\Application\View\ListFields;
use Foresi\Shared\Application\View\ViewFilter;
use Foresi\TaxesAndContributions\Contract\DuePayment;

/**
 * The payments of a year as a list with views (docs/design/list-pages.md, rule 8), by due day. The
 * page once showed the open ones and folded the paid ones under them: they are its shipped views
 * now, after All.
 */
final class TaxPaymentLists implements ListDefinitionSource
{
    public const string KEY = 'taxes.payments';
    public const string STATE = 'state';
    public const string DUE = 'due';
    public const string OPEN = 'open';
    public const string PAID = 'paid';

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
        $states = [DuePayment::STATE_EXPECTED, DuePayment::STATE_OVERDUE, DuePayment::STATE_PAID];

        return $this->list[$this->fields->audience()] ??= new ListDefinition(self::KEY, $this->fields->of(self::KEY, [
            new Field(self::STATE, FieldType::Enum, 'taxes.page.payments.state_column', options: $states, optionLabels: array_combine($states, array_map(static fn (string $state): string => 'taxes.page.payments.state.'.$state, $states))),
            new Field(self::DUE, FieldType::Date, 'taxes.page.payments.due'),
        ]), [
            new DefaultView(ListDefinition::ALL, 'taxes.list.all', showCount: false, position: 0),
            new DefaultView(self::OPEN, 'taxes.list.open', new ViewFilter([new Condition(self::STATE, 'is_none_of', [DuePayment::STATE_PAID])]), position: 1),
            new DefaultView(self::PAID, 'taxes.list.paid', new ViewFilter([new Condition(self::STATE, 'is', DuePayment::STATE_PAID)]), position: 2),
        ]);
    }
}
