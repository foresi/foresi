<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Deals\Application\View;

use Foresi\Catalog\Contract\BillingKind;
use Foresi\Shared\Application\View\DefaultView;
use Foresi\Shared\Application\View\Field;
use Foresi\Shared\Application\View\FieldType;
use Foresi\Shared\Application\View\ListDefinition;
use Foresi\Shared\Application\View\ListDefinitionSource;
use Foresi\Shared\Application\View\ListFields;

/**
 * The lines of a deal on its page as a list with views (docs/design/list-pages.md, rule 10): one
 * list for every deal, the deal the context of its rows. Its one shipped view is All, every line
 * in the deal's order.
 */
final class DealLineLists implements ListDefinitionSource
{
    public const string KEY = 'deals.lines';
    public const string NAME = 'name';
    public const string BILLING = 'billing';
    public const string PROJECT = 'project';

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
        $kinds = array_map(static fn (BillingKind $kind): string => $kind->value, BillingKind::cases());

        return $this->list[$this->fields->audience()] ??= new ListDefinition(self::KEY, $this->fields->of(self::KEY, [
            new Field(self::NAME, FieldType::Text, 'deals.line.column.name'),
            new Field(self::BILLING, FieldType::Enum, 'deals.line.column.billing', options: $kinds, optionLabels: array_combine($kinds, array_map(static fn (string $kind): string => 'deals.billing_kind.'.$kind, $kinds))),
            new Field(self::PROJECT, FieldType::Boolean, 'deals.line.field.has_project'),
        ]), [new DefaultView(ListDefinition::ALL, 'deals.line.tab.all', showCount: false, position: 0)]);
    }
}
