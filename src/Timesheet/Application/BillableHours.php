<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Timesheet\Application;

/**
 * Minutes as the hours an invoice bills: rounded to a hundredth. A minute is
 * 5/3 of a hundredth, so the hundredths of whole minutes end in a third or two
 * and never in a half: adding a third rounds two thirds up and one down.
 */
final class BillableHours
{
    public static function hundredths(int $minutes): int
    {
        return intdiv($minutes * 5 + 1, 3);
    }

    /**
     * The hours as a decimal with two places, such as "25.83".
     */
    public static function decimal(int $minutes): string
    {
        $hundredths = self::hundredths($minutes);

        return \sprintf('%d.%02d', intdiv($hundredths, 100), $hundredths % 100);
    }
}
