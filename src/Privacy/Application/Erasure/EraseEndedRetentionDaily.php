<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Privacy\Application\Erasure;

use Foresi\Instance\Application\Schedule\DailyPeriod;
use Foresi\Instance\Contract\ScheduledJob;
use Psr\Clock\ClockInterface;

/**
 * Erases the records whose retention period has ended once a day from 03:00
 * in the instance's zone, as the exports are purged.
 */
final readonly class EraseEndedRetentionDaily implements ScheduledJob
{
    public const string NAME = 'privacy-retention-end';
    public const int START_HOUR = 3;

    public function __construct(private Erasures $erasures, private ClockInterface $clock)
    {
    }

    public function name(): string
    {
        return self::NAME;
    }

    public function period(\DateTimeImmutable $now, \DateTimeZone $zone): string
    {
        return DailyPeriod::of($now, $zone, self::START_HOUR);
    }

    public function run(?string $lastPeriod): void
    {
        $this->erasures->eraseEndedRetention(\DateTimeImmutable::createFromInterface($this->clock->now()));
    }
}
