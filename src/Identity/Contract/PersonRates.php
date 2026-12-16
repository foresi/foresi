<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Identity\Contract;

use Foresi\Shared\Domain\Money;

/**
 * Port: the hourly rate of a person, which their time is billed at when neither
 * the project nor its client has one (since module API 4.0). Time tracking keeps
 * it. With it, the edit form of a person offers the rate field to the owner;
 * without it there is none. Identity injects it nullable.
 */
interface PersonRates
{
    /** The rate of the person of the membership, null for none. */
    public function of(string $membershipId): ?Money;

    /**
     * Sets the rate, null for none; zero is a rate, for work that is not charged.
     *
     * @throws \DomainException for a negative rate
     */
    public function change(string $membershipId, ?Money $rate): void;
}
