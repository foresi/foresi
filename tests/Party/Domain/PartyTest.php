<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Tests\Party\Domain;

use Foresi\Party\Domain\Address;
use Foresi\Party\Domain\Iban;
use Foresi\Party\Domain\InvalidIban;
use Foresi\Party\Domain\InvalidRegistrationNumber;
use Foresi\Party\Domain\LegalEntity;
use Foresi\Party\Domain\Party;
use Foresi\Party\Domain\PartyKind;
use Foresi\Party\Domain\PartyRole;
use Foresi\Party\Domain\RegistrationNumber;
use Foresi\Party\Domain\VatId;
use Foresi\Party\Domain\VatStatus;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class PartyTest extends TestCase
{
    public function testARestrictedContactIsArchivedAndRestrictedThroughItsLastDay(): void
    {
        $party = new Party(PartyKind::Person, 'Jana Example', null, null, '');

        $party->restrict(new \DateTimeImmutable('2026-12-15 10:00'), new \DateTimeImmutable('2036-12-31'));

        self::assertTrue($party->isArchived());
        self::assertEquals(new \DateTimeImmutable('2026-12-15 10:00'), $party->archivedAt());
        self::assertTrue($party->isRestricted(new \DateTimeImmutable('2036-12-31 23:59')));
        self::assertFalse($party->isRestricted(new \DateTimeImmutable('2037-01-01 00:00')));
        self::assertEquals(new \DateTimeImmutable('2036-12-31'), $party->restrictedUntil());
    }

    public function testARestrictionWithNoKnownEndLastsAndALaterOneReplacesTheLastDay(): void
    {
        $party = new Party(PartyKind::Person, 'Jana Example', null, null, '');
        self::assertFalse($party->isRestricted(new \DateTimeImmutable('2026-12-15')));

        $party->restrict(new \DateTimeImmutable('2026-12-15'), null);
        self::assertTrue($party->isRestricted(new \DateTimeImmutable('2126-12-15')));

        $party->restrict(new \DateTimeImmutable('2027-01-15'), new \DateTimeImmutable('2030-12-31'));
        self::assertFalse($party->isRestricted(new \DateTimeImmutable('2031-01-01')));
    }

    public function testCompanyRequiresRegistrationNumberOrVatId(): void
    {
        $this->expectException(\DomainException::class);

        $this->party(PartyKind::Company, null, null);
    }

    public function testCompanyWithVatIdOnlyIsAccepted(): void
    {
        $party = $this->party(PartyKind::Company, null, VatId::fromString('DE123456789'));

        self::assertSame('Example Company', $party->displayName());
        self::assertSame([PartyRole::Customer], $party->roles());
    }

    public function testPersonNeedsNoIdentifiers(): void
    {
        $party = $this->party(PartyKind::Person, null, null);

        self::assertSame(PartyKind::Person, $party->kind());
        self::assertNull($party->registrationNumber());
        self::assertNull($party->vatId());
    }

    public function testCompanyWithRegistrationNumberIsAccepted(): void
    {
        $number = new RegistrationNumber('DE', 'HRB 1');

        self::assertEquals($number, $this->party(PartyKind::Company, $number, null)->registrationNumber());
    }

    public function testDisplayNameIsRequired(): void
    {
        $this->expectException(\DomainException::class);

        new Party(PartyKind::Person, ' ', null, null, '');
    }

    public function testLegalEntityExposesItsData(): void
    {
        $number = new RegistrationNumber('DE', 'HRB 1');
        $entity = new LegalEntity(
            'Example Company',
            $number,
            null,
            $this->address(),
            VatStatus::NotRegistered,
            'Register entry 1',
        );

        self::assertSame('Example Company', $entity->name());
        self::assertSame($number, $entity->registrationNumber());
        self::assertNull($entity->vatId());
        self::assertSame(VatStatus::NotRegistered, $entity->vatStatus());
        self::assertSame('Register entry 1', $entity->registerEntry());
        self::assertSame('Example City', $entity->address()->city);
    }

    #[DataProvider('invalidRegistrationNumbers')]
    public function testRegistrationNumberInvariants(string $country, string $value): void
    {
        $this->expectException(InvalidRegistrationNumber::class);

        new RegistrationNumber($country, $value);
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function invalidRegistrationNumbers(): iterable
    {
        yield 'lowercase country' => ['cz', '1'];
        yield 'long country' => ['CZE', '1'];
        yield 'empty country' => ['', '1'];
        yield 'blank value' => ['DE', '  '];
        yield 'empty value' => ['DE', ''];
        yield 'punctuation only' => ['DE', ' - / . '];
    }

    public function testLegalEntityRequiresAName(): void
    {
        $this->expectException(\DomainException::class);

        new LegalEntity(' ', new RegistrationNumber('DE', '1'), null, $this->address(), VatStatus::Registered, '');
    }

    public function testIbanIsNormalised(): void
    {
        self::assertSame('DE89370400440532013000', Iban::fromString('DE89 3704 0044 0532 0130 00')->toString());
    }

    #[DataProvider('invalidIbans')]
    public function testInvalidIbanRejected(string $bad): void
    {
        $this->expectException(InvalidIban::class);

        Iban::fromString($bad);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function invalidIbans(): iterable
    {
        foreach (['DE843704-0044053201300', '-DE27370400440532013000', 'DE47370400440532013000-', 'DE89370400440532013001', 'DE8937', '89DE370400440532013000', ''] as $bad) {
            yield '' === $bad ? 'empty' : $bad => [$bad];
        }
    }

    private function party(PartyKind $kind, ?RegistrationNumber $number, ?VatId $vatId): Party
    {
        return new Party($kind, 'Example Company', $number, $vatId, '', [PartyRole::Customer]);
    }

    private function address(): Address
    {
        return new Address('Example Street 1', 'Example City', '100 00', 'CZ');
    }
}
