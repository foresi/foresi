<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Tests\Timesheet\Application;

use Foresi\Shared\Domain\Currency;
use Foresi\Shared\Domain\Money;
use Foresi\Timesheet\Application\BillableHours;
use Foresi\Timesheet\Application\TimeEntryRow;
use Foresi\Timesheet\Application\UnbilledValue;
use Foresi\Timesheet\Application\ValuedTime;
use PHPUnit\Framework\TestCase;

/**
 * What time not invoiced yet is worth (ADR 0056): the minutes at one rate
 * summed, made hours rounded to a hundredth, times the rate; each currency
 * apart; time without a rate counted, but worth nothing.
 */
final class UnbilledValueTest extends TestCase
{
    public function testTheTimeAtOneRateIsValuedAsAnInvoiceLineBillsIt(): void
    {
        // 25 h 50 min at 950 CZK: 25.83 h, as the invoice bills it.
        $value = UnbilledValue::of([$this->valued(1_000, '950'), $this->valued(550, '950')]);

        self::assertSame(1_550, $value->minutes);
        self::assertSame(0, $value->unratedMinutes);
        self::assertSame(['CZK' => 2_453_850], array_map(static fn (Money $amount): int => $amount->minor(), $value->amounts));
    }

    public function testEachRateIsItsLineAndEachCurrencyStaysApart(): void
    {
        $value = UnbilledValue::of([
            // Time without a rate first: the rest is still counted after it.
            $this->valued(45, null),
            $this->valued(60, '1000'),
            $this->valued(15, null),
            $this->valued(30, '800'),
            $this->valued(90, '40', 'EUR'),
            // The same amount in another currency is another line.
            $this->valued(60, '1000', 'EUR'),
        ]);

        self::assertSame(300, $value->minutes);
        self::assertSame(60, $value->unratedMinutes);
        self::assertSame(['CZK' => 140_000, 'EUR' => 106_000], array_map(static fn (Money $amount): int => $amount->minor(), $value->amounts));
        self::assertFalse($value->isEmpty());
    }

    public function testNoTimeIsWorthNothing(): void
    {
        $value = UnbilledValue::of([]);

        self::assertTrue($value->isEmpty());
        self::assertSame([], $value->amounts);
    }

    public function testTheHoursAreRoundedToAHundredth(): void
    {
        self::assertSame('25.83', BillableHours::decimal(1_550));
        self::assertSame('0.02', BillableHours::decimal(1));
        self::assertSame('0.03', BillableHours::decimal(2));
        self::assertSame('1.00', BillableHours::decimal(60));
        self::assertSame(2_583, BillableHours::hundredths(1_550));
    }

    private function valued(int $minutes, ?string $rate, string $currency = 'CZK'): ValuedTime
    {
        $entry = new TimeEntryRow('e', 'p', 'Project', null, null, 'm', 'Person', new \DateTimeImmutable('2026-12-01'), $minutes, null, null, '', true, false, false, false);

        return new ValuedTime($entry, null === $rate ? null : Money::of($rate, Currency::of($currency)));
    }
}
