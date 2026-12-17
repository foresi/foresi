<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\CashFlow\Contract;

use Foresi\Shared\Contract\Refused;
use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;

/**
 * A module that keeps the expected day of a forecast subject itself, beside
 * the record, instead of Cash flow keeping it, such as the day the unbilled
 * time of a project is to be invoiced. foresi_set_expected_date and
 * foresi_clear_expected_date hand a subject of its type to it, and its source
 * dates the flows by it. Since module API 4.5.
 */
#[AutoconfigureTag(self::TAG)]
interface ExpectedDateKeeper
{
    public const string TAG = 'foresi.cash_flow.expected_date_keeper';

    /**
     * The subject type it keeps the day of, as its flows name it, such as "project_unbilled_time".
     */
    public function subjectType(): string;

    /**
     * Sets the day, or moves it.
     *
     * @throws Refused such as a subject that does not exist or that the caller may not change
     */
    public function expect(string $subjectId, \DateTimeImmutable $on): void;

    /**
     * Removes the day; removing one that is not set changes nothing.
     *
     * @throws Refused such as a subject that does not exist or that the caller may not change
     */
    public function clear(string $subjectId): void;
}
