<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Tests\Moneta\Application;

use Foresi\Banking\Contract\MovementDirection;
use Foresi\Moneta\Application\Api\MonetaBalance;
use Foresi\Moneta\Application\Api\MonetaEntry;
use Foresi\Moneta\Application\StatementBuilder;
use Foresi\Moneta\Domain\MonetaAccount;
use Foresi\Moneta\Domain\MonetaConnection;
use Foresi\Shared\Domain\Currency;
use Foresi\Shared\Domain\Money;
use PHPUnit\Framework\TestCase;

/**
 * The statements of one read of an account, and the bytes of their files.
 */
final class StatementBuilderTest extends TestCase
{
    private const string IBAN = 'CZ6508000000192000145399';

    public function testTheFileHoldsTheBalanceAndEveryFieldOfTheEntriesSortedByReference(): void
    {
        $entries = [
            new MonetaEntry('R2', MovementDirection::Outgoing, Money::of('20.50', Currency::of('CZK')), new \DateTimeImmutable('2026-11-18'), 'Café Example s.r.o.', '123456789/0800', 'CZ5508000000001234567899', '20260002', '0308', '42', 'Invoice 2026/2'),
            new MonetaEntry('R1', MovementDirection::Incoming, Money::of('1210.00', Currency::of('CZK')), new \DateTimeImmutable('2026-11-17'), null, null, null, null, null, null, null),
        ];
        $balance = new MonetaBalance(Money::of('5000.00', Currency::of('CZK')), new \DateTimeImmutable('2026-11-19 12:00:00', new \DateTimeZone('UTC')));

        $built = StatementBuilder::build($this->account(), $entries, $balance, new \DateTimeImmutable('2026-11-10'), new \DateTimeImmutable('2026-11-20', new \DateTimeZone('UTC')));

        self::assertCount(1, $built);
        self::assertSame('moneta-A1.json', $built[0][1]->name);
        self::assertSame(StatementBuilder::FILE_TYPE, $built[0][1]->mediaType);
        self::assertSame(
            '{"balance":{"amount":500000,"currency":"CZK","on":"2026-11-19"},"entries":['
            .'{"reference":"R1","direction":"incoming","amount":121000,"currency":"CZK","bookedOn":"2026-11-17","counterName":null,"counterAccount":null,"counterIban":null,"variableSymbol":null,"constantSymbol":null,"specificSymbol":null,"message":null},'
            .'{"reference":"R2","direction":"outgoing","amount":2050,"currency":"CZK","bookedOn":"2026-11-18","counterName":"Café Example s.r.o.","counterAccount":"123456789/0800","counterIban":"CZ5508000000001234567899","variableSymbol":"20260002","constantSymbol":"0308","specificSymbol":"42","message":"Invoice 2026/2"}'
            .']}',
            $built[0][1]->contents,
        );
    }

    public function testABalanceWithoutEntriesStillMakesTheCheckpointStatement(): void
    {
        $balance = new MonetaBalance(Money::of('5000.00', Currency::of('CZK')), new \DateTimeImmutable('2026-11-20 09:00:00', new \DateTimeZone('UTC')));

        $built = StatementBuilder::build($this->account(), [], $balance, new \DateTimeImmutable('2026-11-10'), new \DateTimeImmutable('2026-11-20', new \DateTimeZone('UTC')));

        self::assertCount(1, $built);
        self::assertSame([], $built[0][0]->entries);
        self::assertSame(500000, $built[0][0]->closingBalance?->minor());
        self::assertSame('2026-11-20', $built[0][0]->to?->format('Y-m-d'));
    }

    public function testNeitherEntriesNorABalanceMakeNoStatement(): void
    {
        self::assertSame([], StatementBuilder::build($this->account(), [], null, new \DateTimeImmutable('2026-11-10'), new \DateTimeImmutable('2026-11-20', new \DateTimeZone('UTC'))));
    }

    private function account(): MonetaAccount
    {
        return new MonetaAccount(new MonetaConnection('Main', 'sealed', null, 'user-1', new \DateTimeImmutable('2026-11-20 12:00:00')), 'A1', self::IBAN, Currency::of('CZK'), null, null);
    }
}
