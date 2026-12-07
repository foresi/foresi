<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Tests\Moneta\Application;

use Foresi\Banking\Contract\MovementDirection;
use Foresi\Moneta\Application\Api\MonetaEntry;
use Foresi\Moneta\Application\EntryMapping;
use Foresi\Moneta\Infrastructure\Http\HttpMonetaClient;
use Foresi\Shared\Domain\Currency;
use Foresi\Shared\Domain\Money;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

final class EntryMappingTest extends TestCase
{
    private const string OWN = 'CZ0606000000000012345679';

    public function testAnIncomingEntryTakesTheDebtorAsCounterparty(): void
    {
        $movement = EntryMapping::toParsedMovement($this->entry(MovementDirection::Incoming), self::OWN);

        self::assertSame(MovementDirection::Incoming, $movement->direction);
        self::assertSame(self::OWN, $movement->ownAccount);
        self::assertSame('Example Customer s.r.o.', $movement->counterName);
        self::assertSame('35 1234567890/0800', $movement->counterAccount);
        self::assertSame(1250050, $movement->amount->minor());
        self::assertSame('2026-12-07', $movement->bookedOn->format('Y-m-d'));
    }

    public function testAnOutgoingEntryTakesTheCreditor(): void
    {
        $movement = EntryMapping::toParsedMovement($this->entry(MovementDirection::Outgoing, name: 'Example Supplier a.s.', account: '27 4400556677/0800'), self::OWN);

        self::assertSame(MovementDirection::Outgoing, $movement->direction);
        self::assertSame('Example Supplier a.s.', $movement->counterName);
        self::assertSame('27 4400556677/0800', $movement->counterAccount);
    }

    public function testTheVariableSymbolComesFromTheCreditorReference(): void
    {
        self::assertSame('2026001', EntryMapping::toParsedMovement($this->entry(MovementDirection::Incoming, vs: '2026001'), self::OWN)->variableSymbol);
    }

    public function testTheEntryReferenceIsTheBankReference(): void
    {
        self::assertSame('0012345679:20261207:00001:1', EntryMapping::toParsedMovement($this->entry(MovementDirection::Incoming), self::OWN)->bankReference);
    }

    public function testAnEntryWithoutAVariableSymbolMapsToNull(): void
    {
        self::assertNull(EntryMapping::toParsedMovement($this->entry(MovementDirection::Incoming, vs: null), self::OWN)->variableSymbol);
    }

    public function testTheCounterIbanIsCarriedOver(): void
    {
        $movement = EntryMapping::toParsedMovement($this->entry(MovementDirection::Incoming, iban: 'CZ5306000000000098765431'), self::OWN);

        self::assertSame('CZ5306000000000098765431', $movement->counterIban);
    }

    public function testUnknownSymbolsAndMessageAreNullUntilVerified(): void
    {
        $page = json_decode((string) file_get_contents(__DIR__.'/../Fixtures/transactions-page-0.json'), true, flags: \JSON_THROW_ON_ERROR);
        self::assertIsArray($page);
        $page['pageCount'] = 1;
        $client = new HttpMonetaClient(new MockHttpClient([new MockResponse(json_encode($page, \JSON_THROW_ON_ERROR))], 'https://api.moneta.cz'), new NullLogger());

        $entry = $client->bookedEntries('token', '0012345679', new \DateTimeImmutable('2026-12-01'), new \DateTimeImmutable('2026-12-07'))[0];
        $movement = EntryMapping::toParsedMovement($entry, self::OWN);

        self::assertNull($movement->constantSymbol);
        self::assertNull($movement->specificSymbol);
        self::assertNull($movement->message);
    }

    private function entry(MovementDirection $direction, string $name = 'Example Customer s.r.o.', string $account = '35 1234567890/0800', ?string $vs = null, ?string $iban = null): MonetaEntry
    {
        return new MonetaEntry(
            reference: '0012345679:20261207:00001:1',
            direction: $direction,
            amount: Money::of('12500.50', Currency::of('CZK')),
            bookedOn: new \DateTimeImmutable('2026-12-07'),
            counterName: $name,
            counterAccount: $account,
            counterIban: $iban,
            variableSymbol: $vs,
            constantSymbol: null,
            specificSymbol: null,
            message: null,
        );
    }
}
