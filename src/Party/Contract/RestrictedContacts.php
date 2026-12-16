<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Party\Contract;

/**
 * The contacts restricted on a person's erasure request (GDPR Art. 18) while
 * the records the law keeps name them: a module offers them for nothing new
 * and sends them no mail, such as a payment reminder.
 */
interface RestrictedContacts
{
    /**
     * Those of the contacts restricted on this day.
     *
     * @param list<string> $partyIds
     *
     * @return list<string>
     */
    public function of(array $partyIds, \DateTimeImmutable $today): array;

    /**
     * Restricts the contacts until the last day, or with no known end; a
     * later restriction of the same contact replaces its last day.
     *
     * @param list<string> $partyIds
     */
    public function restrict(array $partyIds, \DateTimeImmutable $at, ?\DateTimeImmutable $until): void;
}
