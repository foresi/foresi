<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Shared\Contract\Privacy;

/**
 * How long a country's law makes a firm keep a kind of record: whole years
 * from the end of the calendar year of the record's date, and the law that
 * says so, as the firm's owner and the person are told.
 *
 * @since module API 4.2
 */
final readonly class RetentionPeriod
{
    public function __construct(public int $years, public string $legalBasis)
    {
        if ($years < 1) {
            throw new \InvalidArgumentException('A retention period is at least one year.');
        }
        if ('' === trim($legalBasis)) {
            throw new \InvalidArgumentException('A retention period names the law that sets it.');
        }
    }

    /**
     * The last day a record of this date is kept: the end of its calendar
     * year, then the period's years.
     */
    public function until(\DateTimeImmutable $dated): \DateTimeImmutable
    {
        return $dated->modify(\sprintf('last day of december this year +%d years', $this->years))->setTime(0, 0);
    }
}
