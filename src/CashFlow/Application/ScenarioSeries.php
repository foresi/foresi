<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\CashFlow\Application;

use Foresi\Shared\Domain\Money;

/**
 * Another scenario next to the one the forecast is computed for (ADR 0055):
 * its closing balance in each period of the forecast, its lowest point, the
 * first day under the minimum balance and its balance at the end. The
 * periods, the balance today and the filters are those of the forecast.
 */
final readonly class ScenarioSeries
{
    /**
     * @param list<Money> $closings the closing balance of each period, in the order of the periods
     */
    public function __construct(
        public string $scenarioId,
        public array $closings,
        public Money $lowest,
        public \DateTimeImmutable $lowestOn,
        public ?\DateTimeImmutable $shortfallOn,
        public Money $end,
    ) {
    }
}
