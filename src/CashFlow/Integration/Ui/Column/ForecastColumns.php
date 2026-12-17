<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\CashFlow\Integration\Ui\Column;

use Foresi\CashFlow\Application\Forecast;
use Foresi\CashFlow\Application\PeriodForecast;
use Foresi\CashFlow\Application\View\ForecastLists;
use Foresi\CashFlow\Infrastructure\Column\ForecastRow;
use Foresi\CashFlow\Infrastructure\Screen\ForecastScreen;
use Foresi\Shared\Domain\Money;
use Foresi\Shared\Domain\View\AttributeType;
use Foresi\Ui\Contract\Attribute;
use Foresi\Ui\Contract\DataSource;

/**
 * The columns of the forecast table: the row, locked, a week or a month each, and what is expected
 * without a day, outside the balance, only when something is. The context holds the forecast.
 */
final readonly class ForecastColumns implements DataSource
{
    public const string LIST = ForecastLists::KEY;

    public function __construct(private ForecastScreen $screen)
    {
    }

    public function attributes(string $list): iterable
    {
        if (self::LIST !== $list) {
            return [];
        }
        $label = static fn (ForecastRow $row): string => $row->label;
        $attributes = [new Attribute('row', 'cash_flow.table.row', AttributeType::Text, $label, defaultVisible: true, defaultPosition: 10, cell: $label, locked: true)];
        $most = max(ForecastScreen::MONTH_COUNT, ForecastScreen::WEEK_COUNT);
        for ($index = 0; $index < $most; ++$index) {
            $attributes[] = new Attribute(
                'period_'.($index + 1),
                'cash_flow.table.period',
                AttributeType::Money,
                static fn (ForecastRow $row): ?Money => $row->figures[$index]->amount,
                defaultVisible: true,
                defaultPosition: 20 + $index,
                cell: fn (ForecastRow $row): array => $this->screen->figure($row->figures[$index]),
                available: static fn (array $context): bool => isset(self::periods($context)[$index]),
                series: true,
                named: fn (array $context): array => $this->screen->column(self::periods($context)[$index]),
            );
        }
        $attributes[] = new Attribute(
            ForecastScreen::UNDATED,
            'cash_flow.table.undated',
            AttributeType::Money,
            static fn (ForecastRow $row): ?Money => $row->undated?->amount,
            defaultVisible: true,
            defaultPosition: 20 + $most,
            cell: fn (ForecastRow $row): array => $this->screen->figure($row->undated),
            available: static fn (array $context): bool => ($context['forecast'] ?? null) instanceof Forecast && !$context['forecast']->undated->isEmpty(),
            named: fn (): array => $this->screen->undatedColumn(),
        );

        return $attributes;
    }

    /**
     * @param array<string, mixed> $context
     *
     * @return list<PeriodForecast>
     */
    private static function periods(array $context): array
    {
        $forecast = $context['forecast'] ?? null;

        return $forecast instanceof Forecast ? $forecast->periods : [];
    }
}
