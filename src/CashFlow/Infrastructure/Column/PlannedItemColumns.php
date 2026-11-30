<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\CashFlow\Infrastructure\Column;

use Foresi\CashFlow\Application\View\PlannedItemLists;
use Foresi\CashFlow\Infrastructure\Screen\PlannedItemScreen;
use Foresi\Shared\Domain\Money;
use Foresi\Shared\Domain\View\AttributeType;
use Foresi\Ui\Contract\Attribute;
use Foresi\Ui\Contract\DataSource;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * The columns of the planned items, those their pages always showed: the name, the
 * counterparty, the category, how it repeats, the next occurrence, the amount and whether the
 * forecast counts it.
 */
final readonly class PlannedItemColumns implements DataSource
{
    public const string LIST = PlannedItemLists::KEY;

    public function __construct(private PlannedItemScreen $screen, private TranslatorInterface $translator)
    {
    }

    public function attributes(string $list): iterable
    {
        if (self::LIST !== $list) {
            return [];
        }
        $label = static fn (string $key): string => 'cash_flow.planned.column.'.$key;
        $none = fn (string $key): array => ['empty' => $this->translator->trans('cash_flow.planned.none.'.$key)];
        $counterparty = static fn (PlannedItemRow $row): ?string => $row->item->counterparty()?->displayName();
        $category = fn (PlannedItemRow $row): string => $this->screen->category($row->item->category());
        $repeat = fn (PlannedItemRow $row): string => $this->screen->repeat($row->item);

        return [
            new Attribute('name', $label('name'), AttributeType::Text, static fn (PlannedItemRow $row): string => $row->item->name(), defaultVisible: true, defaultPosition: 10, cell: static fn (PlannedItemRow $row): string => $row->item->name(), locked: true, truncate: true),
            new Attribute('counterparty', 'cash_flow.planned.field.counterparty', AttributeType::Text, $counterparty, defaultVisible: true, defaultPosition: 20, cell: static fn (PlannedItemRow $row): array|string => $counterparty($row) ?? $none('counterparty'), phone: false, wide: true, truncate: true),
            new Attribute('category', $label('category'), AttributeType::Text, $category, defaultVisible: true, defaultPosition: 30, cell: $category, phone: false),
            new Attribute('repeat', $label('repeat'), AttributeType::Text, $repeat, defaultVisible: true, defaultPosition: 40, cell: $repeat, phone: false),
            new Attribute('next', $label('next'), AttributeType::Date, static fn (PlannedItemRow $row): ?\DateTimeImmutable => $row->next, defaultVisible: true, defaultPosition: 50, cell: fn (PlannedItemRow $row): array|string => $row->next instanceof \DateTimeImmutable ? $this->screen->day($row->next) : $none('next')),
            new Attribute('amount', $label('amount'), AttributeType::Money, static fn (PlannedItemRow $row): Money => $row->item->amount(), defaultVisible: true, defaultPosition: 60, cell: fn (PlannedItemRow $row): string => $this->screen->amount($row->item)),
            new Attribute('included', $label('included'), AttributeType::Boolean, static fn (PlannedItemRow $row): bool => $row->item->isIncluded(), defaultVisible: true, defaultPosition: 70, cell: fn (PlannedItemRow $row): array => ['badges' => $this->screen->states($row->item)], phone: false),
        ];
    }
}
