<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Tests\Shared\Domain;

use Foresi\Shared\Domain\Decimals;
use PHPUnit\Framework\TestCase;

final class DecimalsTest extends TestCase
{
    public function testShortestDropsTrailingAndLeadingZeros(): void
    {
        self::assertSame('25.1', Decimals::shortest('25.100'));
        self::assertSame('7', Decimals::shortest('007'));
        self::assertSame('1', Decimals::shortest('1.000'));
    }

    public function testIsPositive(): void
    {
        self::assertTrue(Decimals::isPositive('0.001'));
        self::assertFalse(Decimals::isPositive('0'));
        self::assertFalse(Decimals::isPositive('-1'));
    }

    public function testDividedByRoundsHalfUpToTheScaleInTheShortestForm(): void
    {
        self::assertSame('0.14991', Decimals::dividedBy('14.991', 100, 9));
        self::assertSame('24.3', Decimals::dividedBy('24.300', 1, 9));
        self::assertSame('0.67', Decimals::dividedBy('2', 3, 2));
    }

    public function testWithPlacesAddsPlacesButNeverCutsThem(): void
    {
        self::assertSame('25.140', Decimals::withPlaces('25.14', 3));
        self::assertSame('25.1234', Decimals::withPlaces('25.1234', 3));
        self::assertSame('25.140', Decimals::withPlaces('25.140', 3), 'As many places as asked stay as they are.');
    }

    public function testANonNumberIsRefused(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        Decimals::shortest('x');
    }

    public function testADivisionByZeroIsRefused(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        Decimals::dividedBy('1', 0, 2);
    }
}
