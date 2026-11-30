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

/**
 * The parts a VAT period adds up from, its documents, recurring invoices and plans, as a list with
 * views in the period's sheet (docs/design/list-pages.md, rule 10): one list for every period, the
 * period the context of its rows. Its one shipped view is All.
 */
final class VatPartLists implements ListDefinitionSource
{
    public const string KEY = 'vat.period_parts';
    public const string PART = 'part';
    /** The parts in their order. */
    public const array PARTS = ['documents', 'schedules', 'plans'];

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
            new Field(self::PART, FieldType::Enum, 'vat.page.sheet.part_column', options: self::PARTS, optionLabels: array_combine(self::PARTS, array_map(static fn (string $part): string => 'vat.page.part.'.$part, self::PARTS))),
        ]), [new DefaultView(ListDefinition::ALL, 'vat.list.all', showCount: false, position: 0)]);
    }
}
