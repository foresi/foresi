<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Timesheet\Application;

use Foresi\Shared\Domain\Money;

/**
 * What time not invoiced yet is worth (ADR 0056): its minutes, the minutes of
 * them without a rate, and its amount in each currency of its rates, never
 * converted. The minutes at one rate are summed, turned into hours rounded to
 * a hundredth and multiplied by the rate, as an invoice line bills them.
 */
final readonly class UnbilledValue
{
    /**
     * @param array<string, Money> $amounts by currency code, the codes in order
     */
    public function __construct(
        public int $minutes,
        public int $unratedMinutes,
        public array $amounts,
    ) {
    }

    /**
     * @param iterable<ValuedTime> $times
     */
    public static function of(iterable $times): self
    {
        $minutes = 0;
        $unrated = 0;
        /** @var array<string, array{Money, int}> $atRate the rate and its minutes, by currency and rate */
        $atRate = [];
        foreach ($times as $time) {
            $minutes += $time->minutes();
            if (!$time->rate instanceof Money) {
                $unrated += $time->minutes();
                continue;
            }
            $key = $time->rate->currency()->code().'/'.$time->rate->minor();
            $atRate[$key] = [$time->rate, ($atRate[$key][1] ?? 0) + $time->minutes()];
        }
        $amounts = [];
        foreach ($atRate as [$rate, $rated]) {
            $amount = $rate->multipliedBy(BillableHours::decimal($rated));
            $code = $rate->currency()->code();
            $amounts[$code] = isset($amounts[$code]) ? $amounts[$code]->plus($amount) : $amount;
        }
        ksort($amounts);

        return new self($minutes, $unrated, $amounts);
    }

    public function isEmpty(): bool
    {
        return 0 === $this->minutes;
    }
}
