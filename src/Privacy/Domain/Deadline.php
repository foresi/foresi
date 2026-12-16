<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Privacy\Domain;

/**
 * The deadline of a request (GDPR Art. 12(3)): one month from the day it was
 * received, extended by at most two further months. A month runs to the same
 * day of the month it ends in, or to that month's last day when it has no such
 * day: received on 31 January, due on 28 February (29 in a leap year).
 */
final class Deadline
{
    /** The months the firm has to answer. */
    public const int MONTHS = 1;

    /** The months it may add when a request is complex or there are many. */
    public const int MAX_EXTENSION = 2;

    private function __construct()
    {
    }

    public static function of(\DateTimeImmutable $receivedOn, int $extensionMonths = 0): \DateTimeImmutable
    {
        return self::addMonths($receivedOn, self::MONTHS + $extensionMonths);
    }

    public static function addMonths(\DateTimeImmutable $day, int $months): \DateTimeImmutable
    {
        $first = $day->setTime(0, 0)->modify('first day of this month')->modify(\sprintf('+%d months', $months));
        $last = (int) $first->format('t');

        return $first->setDate((int) $first->format('Y'), (int) $first->format('n'), min((int) $day->format('j'), $last));
    }
}
