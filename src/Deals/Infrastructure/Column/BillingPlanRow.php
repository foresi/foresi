<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Deals\Infrastructure\Column;

use Foresi\Deals\Application\BillingEntryView;
use Foresi\Deals\Application\View\BillingPlanLists;

/**
 * A planned invoice of a deal as a row of the deal's page: the entry, and what its cells show, as
 * the page words them: its text, its kind, its day or "No date", its state and its amount.
 */
final readonly class BillingPlanRow
{
    /**
     * @param array<string, mixed> $expected the cell of the day
     * @param array<string, mixed> $state    the cell of the state, a link to the invoice once invoiced
     */
    public function __construct(
        public BillingEntryView $view,
        public string $text,
        public string $kind,
        public array $expected,
        public array $state,
        public string $amount,
    ) {
    }

    /**
     * The value of a field of the list, as RowConditions compares it.
     */
    public function value(string $field): mixed
    {
        return match ($field) {
            BillingPlanLists::TEXT => $this->text,
            BillingPlanLists::KIND => $this->view->entry->kind()->value,
            BillingPlanLists::EXPECTED => $this->view->entry->expectedOn(),
            BillingPlanLists::STATE => $this->view->state,
            default => null,
        };
    }
}
