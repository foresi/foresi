<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Deals\Integration\Ui\Column;

use Foresi\Deals\Application\View\BillingPlanLists;
use Foresi\Deals\Infrastructure\Column\BillingPlanRow;
use Foresi\Shared\Domain\View\AttributeType;
use Foresi\Ui\Contract\Attribute;
use Foresi\Ui\Contract\DataSource;

/**
 * The columns of the billing plan of a deal, those its page always showed: the text of the
 * invoice, its kind, the expected day, its state and its amount. The text names the row.
 */
final readonly class BillingPlanColumns implements DataSource
{
    public const string LIST = BillingPlanLists::KEY;

    public function attributes(string $list): iterable
    {
        if (self::LIST !== $list) {
            return [];
        }
        $label = static fn (string $key): string => 'deals.billing.column.'.$key;

        return [
            new Attribute('text', $label('text'), AttributeType::Text, static fn (BillingPlanRow $row): string => $row->text, defaultVisible: true, defaultPosition: 10, cell: static fn (BillingPlanRow $row): string => $row->text, locked: true, truncate: true),
            new Attribute('kind', $label('kind'), AttributeType::Text, static fn (BillingPlanRow $row): string => $row->kind, defaultVisible: true, defaultPosition: 20, cell: static fn (BillingPlanRow $row): string => $row->kind, phone: false),
            new Attribute('expected', $label('expected_on'), AttributeType::Date, static fn (BillingPlanRow $row): ?\DateTimeImmutable => $row->view->entry->expectedOn(), defaultVisible: true, defaultPosition: 30, cell: static fn (BillingPlanRow $row): array => $row->expected, phone: false),
            new Attribute('state', $label('state'), AttributeType::Text, static fn (BillingPlanRow $row): string => $row->view->state, defaultVisible: true, defaultPosition: 40, cell: static fn (BillingPlanRow $row): array => $row->state, phone: false),
            new Attribute('amount', $label('amount'), AttributeType::Money, static fn (BillingPlanRow $row): string => $row->amount, defaultVisible: true, defaultPosition: 50, cell: static fn (BillingPlanRow $row): string => $row->amount),
        ];
    }
}
