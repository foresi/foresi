<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\TaxesAndContributions\Integration\Ui\Column;

use Foresi\Shared\Domain\Money;
use Foresi\Shared\Domain\View\AttributeType;
use Foresi\TaxesAndContributions\Application\View\MethodComparisonLists;
use Foresi\TaxesAndContributions\Contract\ExpenseMethod;
use Foresi\TaxesAndContributions\Infrastructure\Column\ComparisonRow;
use Foresi\TaxesAndContributions\Integration\Ui\Screen\TaxesScreen;
use Foresi\Ui\Contract\Attribute;
use Foresi\Ui\Contract\DataSource;

/**
 * The columns of the expense methods compared: the figure, locked, and a column for each method the
 * year computes, the cheaper one said in its header.
 */
final readonly class MethodComparisonColumns implements DataSource
{
    public const string LIST = MethodComparisonLists::KEY;

    public function __construct(private TaxesScreen $screen)
    {
    }

    public function attributes(string $list): iterable
    {
        if (self::LIST !== $list) {
            return [];
        }
        $label = static fn (ComparisonRow $row): string => $row->label;
        $attributes = [new Attribute('row', 'taxes.page.summary.item', AttributeType::Text, $label, defaultVisible: true, defaultPosition: 10, cell: $label, locked: true)];
        foreach (ExpenseMethod::cases() as $index => $method) {
            $attributes[] = new Attribute(
                'method_'.$method->value,
                'taxes.method.'.$method->value,
                AttributeType::Money,
                static fn (ComparisonRow $row): ?Money => ($row->methods[$method->value] ?? null)?->amount,
                defaultVisible: true,
                defaultPosition: 20 + $index,
                cell: fn (ComparisonRow $row): array => $this->screen->figure($row->methods[$method->value] ?? null, false),
                available: static fn (array $context): bool => \is_array($context['methods'] ?? null) && \array_key_exists($method->value, $context['methods']),
                named: fn (array $context): array => $this->screen->methodHeader($method, \is_array($context['methods'] ?? null) && true === ($context['methods'][$method->value] ?? false)),
            );
        }

        return $attributes;
    }
}
