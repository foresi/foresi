<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\TaxesAndContributions\Integration\Ui\Column;

use Foresi\Shared\Domain\Money;
use Foresi\Shared\Domain\View\AttributeType;
use Foresi\TaxesAndContributions\Application\View\TaxPaymentLists;
use Foresi\TaxesAndContributions\Infrastructure\Column\PaymentRow;
use Foresi\Ui\Contract\Attribute;
use Foresi\Ui\Contract\DataSource;

/**
 * The columns of the payments, those the page always showed: the due day, the payment, locked, its
 * amount and its state.
 */
final readonly class TaxPaymentColumns implements DataSource
{
    public const string LIST = TaxPaymentLists::KEY;

    public function attributes(string $list): iterable
    {
        if (self::LIST !== $list) {
            return [];
        }
        $label = static fn (PaymentRow $row): string => $row->label;

        return [
            new Attribute('due', 'taxes.page.payments.due', AttributeType::Date, static fn (PaymentRow $row): \DateTimeImmutable => $row->dueOn, defaultVisible: true, defaultPosition: 10, cell: static fn (PaymentRow $row): string => $row->due),
            new Attribute('payment', 'taxes.page.payments.payment', AttributeType::Text, $label, defaultVisible: true, defaultPosition: 20, cell: $label, locked: true),
            new Attribute('amount', 'taxes.page.payments.amount', AttributeType::Money, static fn (PaymentRow $row): Money => $row->money, defaultVisible: true, defaultPosition: 30, cell: static fn (PaymentRow $row): array => ['figure' => $row->amount]),
            new Attribute('state', 'taxes.page.payments.state_column', AttributeType::Text, static fn (PaymentRow $row): string => $row->state, defaultVisible: true, defaultPosition: 40, cell: static fn (PaymentRow $row): array => ['label' => $row->stateLabel, 'tone' => $row->tone]),
        ];
    }
}
