<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Moneta\Infrastructure\Schedule;

use Foresi\Instance\Contract\ScheduledJob;
use Foresi\Moneta\Application\SyncMonetaAccounts;
use Psr\Clock\ClockInterface;

/**
 * Reads the accounts of the MONETA connections once an hour. The period is the
 * hour in UTC, which never repeats when the clocks go back. A bank error is
 * recorded on the account or the connection and does not fail the run, so the
 * hour is not tried again every few minutes.
 */
final readonly class MonetaSyncHourly implements ScheduledJob
{
    public const string NAME = 'moneta-sync';

    public function __construct(private SyncMonetaAccounts $sync, private ClockInterface $clock)
    {
    }

    public function name(): string
    {
        return self::NAME;
    }

    public function period(\DateTimeImmutable $now, \DateTimeZone $zone): string
    {
        return $now->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d\TH');
    }

    public function run(?string $lastPeriod): void
    {
        $this->sync->syncAll(\DateTimeImmutable::createFromInterface($this->clock->now()));
    }
}
