<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Privacy\Application\Export;

use Foresi\Instance\Application\Schedule\DailyPeriod;
use Foresi\Instance\Contract\ScheduledJob;
use Psr\Clock\ClockInterface;

/**
 * Removes the expired exports of requests once a day from 03:00 in the
 * instance's zone, as the trashes are emptied.
 */
final readonly class PurgeExportsDaily implements ScheduledJob
{
    public const string NAME = 'privacy-exports-purge';
    public const int START_HOUR = 3;

    public function __construct(private PurgeExpiredExports $purge, private ClockInterface $clock)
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
        $this->purge->run(\DateTimeImmutable::createFromInterface($this->clock->now()));
    }
}
