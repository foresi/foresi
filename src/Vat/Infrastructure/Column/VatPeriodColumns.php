<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Vat\Infrastructure\Column;

use Foresi\Shared\Domain\Money;
use Foresi\Shared\Domain\View\AttributeType;
use Foresi\Ui\Contract\Attribute;
use Foresi\Ui\Contract\DataSource;
use Foresi\Vat\Application\PeriodView;
use Foresi\Vat\Application\View\VatPeriodLists;
use Foresi\Vat\Infrastructure\Screen\VatScreen;

/**
 * The columns of the VAT periods, those the page always showed: the period, locked, its output and
 * input VAT, what it comes to and whether that is to pay, the day the money is awaited and its state.
 */
final readonly class VatPeriodColumns implements DataSource
{
    public const string LIST = VatPeriodLists::KEY;

    public function __construct(private VatScreen $screen)
    {
    }

    public function attributes(string $list): iterable
    {
        if (self::LIST !== $list) {
            return [];
        }
        $period = fn (PeriodView $view): string => $this->screen->periodLabel($view->period);
        $state = function (PeriodView $view): array {
            [$label, $tone] = $this->screen->badge($view);

            return ['label' => $label, 'tone' => $tone];
        };

        return [
            new Attribute('period', 'vat.page.column.period', AttributeType::Text, $period, defaultVisible: true, defaultPosition: 10, cell: $period, locked: true),
            new Attribute('output', 'vat.page.column.output', AttributeType::Money, static fn (PeriodView $view): Money => $view->output, defaultVisible: true, defaultPosition: 20, cell: fn (PeriodView $view): string => $this->screen->amount($view->output)),
            new Attribute('input', 'vat.page.column.input', AttributeType::Money, static fn (PeriodView $view): Money => $view->input, defaultVisible: true, defaultPosition: 30, cell: fn (PeriodView $view): string => $this->screen->amount($view->input)),
            new Attribute('result', 'vat.page.column.result', AttributeType::Money, static fn (PeriodView $view): Money => $view->expected, defaultVisible: true, defaultPosition: 40, cell: fn (PeriodView $view): string => $this->screen->result($view)),
            new Attribute('due', 'vat.page.column.due', AttributeType::Date, static fn (PeriodView $view): ?\DateTimeImmutable => $view->awaitedOn(), defaultVisible: true, defaultPosition: 50, cell: fn (PeriodView $view): string|array => $this->screen->due($view) ?? ['empty' => $this->screen->noDue()]),
            new Attribute('state', 'vat.page.column.state', AttributeType::Text, static fn (PeriodView $view): string => $view->state->value, defaultVisible: true, defaultPosition: 60, cell: $state),
        ];
    }
}
