<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\TaxesAndContributions\Integration\Ui\Column;

use Foresi\Shared\Domain\Money;
use Foresi\Shared\Domain\View\AttributeType;
use Foresi\TaxesAndContributions\Application\View\TaxForecastLists;
use Foresi\TaxesAndContributions\Infrastructure\Column\TaxForecastRow;
use Foresi\TaxesAndContributions\Integration\Ui\Screen\TaxesScreen;
use Foresi\Ui\Contract\Attribute;
use Foresi\Ui\Contract\DataSource;

/**
 * The columns of the forecast by source, those the page always showed: the source, locked, its
 * income and its costs.
 */
final readonly class TaxForecastColumns implements DataSource
{
    public const string LIST = TaxForecastLists::KEY;

    public function __construct(private TaxesScreen $screen)
    {
    }

    public function attributes(string $list): iterable
    {
        if (self::LIST !== $list) {
            return [];
        }
        $label = static fn (TaxForecastRow $row): string => $row->label;

        return [
            new Attribute('certainty', 'taxes.page.forecast.certainty_column', AttributeType::Text, $label, defaultVisible: true, defaultPosition: 10, cell: $label, locked: true),
            new Attribute('income', 'taxes.page.row.income', AttributeType::Money, static fn (TaxForecastRow $row): Money => $row->income, defaultVisible: true, defaultPosition: 20, cell: fn (TaxForecastRow $row): array => ['figure' => $this->screen->amount($row->income)]),
            new Attribute('costs', 'taxes.page.row.costs', AttributeType::Money, static fn (TaxForecastRow $row): Money => $row->costs, defaultVisible: true, defaultPosition: 30, cell: fn (TaxForecastRow $row): array => ['figure' => $this->screen->amount($row->costs)]),
        ];
    }
}
