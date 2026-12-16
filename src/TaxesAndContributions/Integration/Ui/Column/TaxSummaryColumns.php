<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\TaxesAndContributions\Integration\Ui\Column;

use Foresi\Shared\Domain\Money;
use Foresi\Shared\Domain\View\AttributeType;
use Foresi\TaxesAndContributions\Application\View\TaxSummaryLists;
use Foresi\TaxesAndContributions\Infrastructure\Column\SummaryRow;
use Foresi\TaxesAndContributions\Integration\Ui\Screen\TaxesScreen;
use Foresi\Ui\Contract\Attribute;
use Foresi\Ui\Contract\DataSource;

/**
 * The columns of what the owner keeps, those the page always showed: the figure, locked, what it
 * comes to to date and at the year end. A column the year has no figures for is not offered; the
 * year end says in its header when it is a forecast.
 */
final readonly class TaxSummaryColumns implements DataSource
{
    public const string LIST = TaxSummaryLists::KEY;

    public function __construct(private TaxesScreen $screen)
    {
    }

    public function attributes(string $list): iterable
    {
        if (self::LIST !== $list) {
            return [];
        }
        $label = static fn (SummaryRow $row): string => $row->label;

        return [
            new Attribute('row', 'taxes.page.summary.item', AttributeType::Text, $label, defaultVisible: true, defaultPosition: 10, cell: $label, locked: true),
            new Attribute('to_date', 'taxes.page.summary.to_date', AttributeType::Money, static fn (SummaryRow $row): ?Money => $row->toDate?->amount, defaultVisible: true, defaultPosition: 20, cell: fn (SummaryRow $row): array => $this->screen->figure($row->toDate, false), available: static fn (array $context): bool => true === ($context['toDate'] ?? false)),
            new Attribute('year_end', 'taxes.page.summary.year_end', AttributeType::Money, static fn (SummaryRow $row): ?Money => $row->yearEnd?->amount, defaultVisible: true, defaultPosition: 30, cell: fn (SummaryRow $row): array => $this->screen->figure($row->yearEnd, true), available: static fn (array $context): bool => true === ($context['yearEnd'] ?? false), named: fn (array $context): array => $this->screen->yearEndHeader(true === ($context['forecast'] ?? false))),
        ];
    }
}
