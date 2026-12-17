<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\CashFlow\Integration\Ui\Column;

use Foresi\CashFlow\Application\CashFlowStore;
use Foresi\CashFlow\Application\View\PlannedItemLists;
use Foresi\CashFlow\Infrastructure\Column\PlannedItemRow;
use Foresi\CashFlow\Infrastructure\ScenarioNames;
use Foresi\CashFlow\Integration\Ui\Screen\PlannedItemScreen;
use Foresi\Shared\Domain\Money;
use Foresi\Shared\Domain\View\AttributeType;
use Foresi\Ui\Contract\Attribute;
use Foresi\Ui\Contract\DataSource;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * The columns of the planned items, those their pages always showed: the name, the
 * counterparty, the category, how it repeats, the next occurrence, the amount and whether the
 * forecast counts it; and once the firm has two scenarios (ADR 0055), the scenarios an item
 * counts in, as badges in their order, the main one green.
 */
final readonly class PlannedItemColumns implements DataSource
{
    public const string LIST = PlannedItemLists::KEY;

    public function __construct(private PlannedItemScreen $screen, private TranslatorInterface $translator, private CashFlowStore $store, private ScenarioNames $names)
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
        // The scenarios read once for every row of the page.
        $known = null;
        $scenarios = function () use (&$known): array {
            return $known ??= $this->store->scenarios();
        };
        $badges = fn (PlannedItemRow $row): array => $this->scenariosOf($row, $scenarios());

        return [
            new Attribute('name', $label('name'), AttributeType::Text, static fn (PlannedItemRow $row): string => $row->item->name(), defaultVisible: true, defaultPosition: 10, cell: static fn (PlannedItemRow $row): string => $row->item->name(), locked: true, truncate: true),
            new Attribute('counterparty', 'cash_flow.planned.field.counterparty', AttributeType::Text, $counterparty, defaultVisible: true, defaultPosition: 20, cell: static fn (PlannedItemRow $row): array|string => $counterparty($row) ?? $none('counterparty'), phone: false, wide: true, truncate: true),
            new Attribute('category', $label('category'), AttributeType::Text, $category, defaultVisible: true, defaultPosition: 30, cell: $category, phone: false),
            new Attribute('repeat', $label('repeat'), AttributeType::Text, $repeat, defaultVisible: true, defaultPosition: 40, cell: $repeat, phone: false),
            new Attribute('next', $label('next'), AttributeType::Date, static fn (PlannedItemRow $row): ?\DateTimeImmutable => $row->next, defaultVisible: true, defaultPosition: 50, cell: fn (PlannedItemRow $row): array|string => $row->next instanceof \DateTimeImmutable ? $this->screen->day($row->next) : $none('next')),
            new Attribute('amount', $label('amount'), AttributeType::Money, static fn (PlannedItemRow $row): Money => $row->item->amount(), defaultVisible: true, defaultPosition: 60, cell: fn (PlannedItemRow $row): string => $this->screen->amount($row->item)),
            new Attribute('included', $label('included'), AttributeType::Boolean, static fn (PlannedItemRow $row): bool => $row->item->isIncluded(), defaultVisible: true, defaultPosition: 70, cell: fn (PlannedItemRow $row): array => ['badges' => $this->screen->states($row->item)], phone: false),
            new Attribute(PlannedItemLists::SCENARIOS, $label('scenarios'), AttributeType::Text, static fn (PlannedItemRow $row): string => implode(', ', array_column($badges($row), 'label')), defaultVisible: true, defaultPosition: 80, cell: static fn (PlannedItemRow $row): array => ['badges' => $badges($row)], phone: false, available: static fn (): bool => \count($scenarios()) > 1),
        ];
    }

    /**
     * The scenarios an item counts in, in their order, as badges.
     *
     * @param list<\Foresi\CashFlow\Domain\Scenario> $scenarios
     *
     * @return list<array{label: string, tone: string}>
     */
    private function scenariosOf(PlannedItemRow $row, array $scenarios): array
    {
        $badges = [];
        foreach ($scenarios as $scenario) {
            if ($row->item->belongsTo($scenario->id())) {
                $badges[] = ['label' => $this->names->of($scenario), 'tone' => $scenario->isMain() ? 'green' : 'gray'];
            }
        }

        return $badges;
    }
}
