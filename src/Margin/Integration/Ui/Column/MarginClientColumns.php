<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Margin\Integration\Ui\Column;

use Foresi\Margin\Application\MarginRange;
use Foresi\Margin\Application\View\MarginClientLists;
use Foresi\Margin\Infrastructure\Column\MarginLine;
use Foresi\Margin\Integration\Ui\Screen\MarginScreen;
use Foresi\Shared\Domain\Money;
use Foresi\Shared\Domain\View\AttributeType;
use Foresi\Ui\Contract\Attribute;
use Foresi\Ui\Contract\DataSource;

/**
 * The columns of the margin table: the line, locked, a month each of the range shown, and the total
 * of the range, which a hidden month never changes. The context holds the months (YYYY-MM).
 */
final readonly class MarginClientColumns implements DataSource
{
    public const string LIST = MarginClientLists::KEY;

    public function __construct(private MarginScreen $screen)
    {
    }

    public function attributes(string $list): iterable
    {
        if (self::LIST !== $list) {
            return [];
        }
        $line = fn (MarginLine $row): string => $this->screen->lineLabel($row->line);
        $attributes = [new Attribute('line', 'margin.table.row', AttributeType::Text, $line, defaultVisible: true, defaultPosition: 10, cell: $line, locked: true)];
        for ($index = 0; $index < MarginRange::MAX_MONTHS; ++$index) {
            $attributes[] = new Attribute(
                'month_'.($index + 1),
                'margin.table.month',
                AttributeType::Money,
                static fn (MarginLine $row): Money => $row->amount($row->figures[$index]),
                defaultVisible: true,
                defaultPosition: 20 + $index,
                cell: fn (MarginLine $row): array => $this->screen->figure($row, $index),
                available: static fn (array $context): bool => $index < \count(self::months($context)),
                series: true,
                named: fn (array $context): array => [$this->screen->monthLabel(self::months($context)[$index]), ''],
            );
        }
        $attributes[] = new Attribute('total', 'margin.table.total', AttributeType::Money, static fn (MarginLine $row): Money => $row->amount($row->total), defaultVisible: true, defaultPosition: 20 + MarginRange::MAX_MONTHS, cell: fn (MarginLine $row): array => $this->screen->totalFigure($row));

        return $attributes;
    }

    /**
     * @param array<string, mixed> $context
     *
     * @return list<string>
     */
    private static function months(array $context): array
    {
        return \is_array($context['months'] ?? null) ? array_values(array_filter($context['months'], \is_string(...))) : [];
    }
}
