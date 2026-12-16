<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Timesheet\Application;

use Foresi\Timesheet\Domain\PersonRate;

/**
 * Where the hourly rates of people are kept.
 */
interface PersonRateStore
{
    public function of(string $membershipId): ?PersonRate;

    /**
     * The rates of many people, with one read.
     *
     * @param list<string> $membershipIds
     *
     * @return array<string, PersonRate> by membership id; a person without a rate is missing
     */
    public function ofMany(array $membershipIds): array;

    public function add(PersonRate $rate): void;

    public function remove(PersonRate $rate): void;
}
