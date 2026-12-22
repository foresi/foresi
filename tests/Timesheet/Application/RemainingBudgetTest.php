<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Tests\Timesheet\Application;

use Foresi\Shared\Domain\Currency;
use Foresi\Shared\Domain\Money;
use Foresi\Timesheet\Application\RemainingBudget;
use Foresi\Timesheet\Domain\BudgetCounting;
use PHPUnit\Framework\TestCase;

/**
 * What the hours left of a budget are worth (ADR 0067): rounded to a hundredth of an hour as an
 * invoice bills them, nothing over budget and never less, nothing without a rate.
 */
final class RemainingBudgetTest extends TestCase
{
    public function testTheHoursLeftAtTheRate(): void
    {
        // 50 h approved, nothing used, at 950 CZK.
        $pilot = $this->budget(3_000, 0, '950');
        self::assertSame(3_000, $pilot->leftMinutes());
        self::assertSame(0, $pilot->usedPercent());
        self::assertSame(4_750_000, $pilot->leftAmount()?->minor());

        // 25 h 50 min left is 25.83 h, as the invoice would bill it.
        self::assertSame(2_453_850, $this->budget(1_600, 50, '950')->leftAmount()?->minor());
    }

    public function testOverBudgetLeavesNothingAndNeverLess(): void
    {
        $over = $this->budget(600, 690, '1200');
        self::assertTrue($over->isOver());
        self::assertSame(-90, $over->leftMinutes());
        self::assertSame(115, $over->usedPercent());
        self::assertSame(0, $over->leftAmount()?->minor());
    }

    public function testWithoutARateTheHoursAreWorthNothingKnown(): void
    {
        self::assertNull($this->budget(600, 0, null)->leftAmount());
        // A budget whose changes cancel out has no share used.
        self::assertNull($this->budget(0, 0, null)->usedPercent());
    }

    private function budget(int $budget, int $used, ?string $rate): RemainingBudget
    {
        return new RemainingBudget('0190a0a0-0000-7000-8000-000000000001', 'Pilot', null, null, false, BudgetCounting::All, $budget, $used, null === $rate ? null : Money::of($rate, Currency::of('CZK')));
    }
}
