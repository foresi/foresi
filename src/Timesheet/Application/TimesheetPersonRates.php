<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Timesheet\Application;

use Foresi\Identity\Application\People;
use Foresi\Identity\Contract\PersonRates;
use Foresi\Shared\Domain\Money;
use Foresi\Timesheet\Domain\PersonRate;

/**
 * The hourly rates of people, kept by time tracking for Identity's people
 * screens. A change runs in the caller's transaction, which checks that the
 * person may make it.
 */
final readonly class TimesheetPersonRates implements PersonRates
{
    public function __construct(private PersonRateStore $rates, private People $people)
    {
    }

    public function of(string $membershipId): ?Money
    {
        return $this->rates->of($membershipId)?->rate();
    }

    public function change(string $membershipId, ?Money $rate): void
    {
        $current = $this->rates->of($membershipId);
        if (!$rate instanceof Money) {
            if ($current instanceof PersonRate) {
                $this->rates->remove($current);
            }

            return;
        }
        if ($current instanceof PersonRate) {
            $current->change($rate);

            return;
        }
        $membership = $this->people->membership($membershipId) ?? throw new \DomainException('No such person.');
        $this->rates->add(new PersonRate($membership, $rate));
    }
}
