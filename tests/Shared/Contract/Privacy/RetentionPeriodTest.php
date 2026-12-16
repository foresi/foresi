<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Tests\Shared\Contract\Privacy;

use Foresi\Shared\Contract\Privacy\RetentionPeriod;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class RetentionPeriodTest extends TestCase
{
    public function testItEndsOnTheLastDayOfTheYearItsYearsAfterTheRecordsYear(): void
    {
        $period = new RetentionPeriod(1, 'A law');

        self::assertEquals(new \DateTimeImmutable('2027-12-31'), $period->until(new \DateTimeImmutable('2026-01-01 08:30')));
        self::assertEquals(new \DateTimeImmutable('2037-12-31'), new RetentionPeriod(10, 'A law')->until(new \DateTimeImmutable('2027-12-31 23:00')));
        self::assertEquals(new \DateTimeImmutable('2038-12-31'), new RetentionPeriod(10, 'A law')->until(new \DateTimeImmutable('2028-02-29')));
    }

    #[DataProvider('refused')]
    public function testAPeriodIsAYearAtLeastAndNamesItsLaw(int $years, string $basis, string $message): void
    {
        $this->expectExceptionObject(new \InvalidArgumentException($message));

        new RetentionPeriod($years, $basis);
    }

    /**
     * @return iterable<string, array{int, string, string}>
     */
    public static function refused(): iterable
    {
        yield 'no years' => [0, 'A law', 'A retention period is at least one year.'];
        yield 'no law' => [1, ' ', 'A retention period names the law that sets it.'];
    }
}
