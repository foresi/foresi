<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Tests\Moneta\Integration\Privacy;

use Foresi\Moneta\Domain\MonetaAccount;
use Foresi\Moneta\Domain\MonetaConnection;
use Foresi\Moneta\Integration\Privacy\MonetaPersonalData;
use Foresi\Privacy\Contract\RecordValues;
use Foresi\Shared\Contract\Privacy\DataSubject;
use Foresi\Shared\Contract\Privacy\ErasureContext;
use Foresi\Shared\Contract\Privacy\FoundBy;
use Foresi\Shared\Contract\Privacy\FoundRecord;
use Foresi\Shared\Contract\Privacy\FoundRecords;
use Foresi\Shared\Domain\Currency;
use Foresi\Shared\Domain\Id;
use Foresi\Tests\Banking\Support\BankingTestCase;
use Foresi\Tests\Support\Privacy\InMemoryPersonalDataExport;

/**
 * Jana Nováková connected the firm's MONETA token and owns one of its
 * accounts. Her connection and her account are found, and those of others are
 * not.
 */
final class MonetaPersonalDataTest extends BankingTestCase
{
    private MonetaPersonalData $source;
    private string $janaUser;
    private string $otherUser;

    protected function setUp(): void
    {
        parent::setUp();
        // Built here, as nothing asks the sources before the Privacy module does.
        $this->source = new MonetaPersonalData($this->em, self::getContainer()->get(RecordValues::class));
        $this->janaUser = Id::generate();
        $this->otherUser = Id::generate();
    }

    public function testFindsTheConnectionsOfTheUserAndTheAccountsOfTheOwner(): void
    {
        $theirs = $this->connection($this->janaUser);
        $renewed = $this->connection($this->janaUser);
        $other = $this->connection($this->otherUser);
        $owned = $this->account($other, 'JANA Nováková');
        $this->account($theirs, 'Example Firm s.r.o.');
        $this->account($other, null);
        $this->em->flush();

        $found = $this->source->find($this->jana());

        self::assertEquals([
            new FoundRecord('moneta_connection', $theirs->id(), FoundBy::User),
            new FoundRecord('moneta_connection', $renewed->id(), FoundBy::User),
            new FoundRecord('moneta_account', $owned->id(), FoundBy::Mention),
        ], $found->all());
    }

    public function testFindsNothingOfOthersNorWithoutNames(): void
    {
        $other = $this->connection($this->otherUser);
        $this->account($other, 'Jana Nováková');
        $this->em->flush();

        self::assertTrue($this->source->find(new DataSubject([Id::generate()], [$this->janaUser]))->isEmpty());
    }

    public function testExportsTheFoundRecordsWithoutTheToken(): void
    {
        $connection = $this->connection($this->janaUser);
        $renewed = $this->connection($this->janaUser);
        $account = $this->account($connection, 'Jana Nováková');
        $other = $this->connection($this->otherUser);
        $this->account($other, 'Example Firm s.r.o.');
        $this->em->flush();
        $this->em->clear();
        $subject = $this->jana();
        $export = new InMemoryPersonalDataExport();

        $this->source->export($subject, $this->source->find($subject), $export);

        self::assertSame(['moneta_connection', 'moneta_account'], array_keys($export->records));
        self::assertEqualsCanonicalizing([$connection->id(), $renewed->id()], array_keys($export->records['moneta_connection']));
        self::assertSame([$account->id()], array_keys($export->records['moneta_account']));
        $values = $export->valuesOf('moneta_connection', $connection->id()) ?? [];
        self::assertSame($this->janaUser, $values['connected_by'] ?? null);
        self::assertArrayNotHasKey('sealed_token', $values);
        self::assertSame('Jana Nováková', $export->valuesOf('moneta_account', $account->id())['owner'] ?? null);
        self::assertSame($connection->id(), $export->valuesOf('moneta_account', $account->id())['connection_id'] ?? null);
        self::assertSame([], $export->files);
    }

    public function testErasureComesLater(): void
    {
        $this->expectException(\LogicException::class);
        $this->expectExceptionMessageIsOrContains('Erasure of personal data comes in a later release.');

        $this->source->erase($this->jana(), new FoundRecords(), new ErasureContext(Id::generate(), new \DateTimeImmutable('2026-12-07 10:00:00')));
    }

    private function jana(): DataSubject
    {
        return new DataSubject([Id::generate()], [$this->janaUser], ['jana.novakova@example.com'], ['Jana Nováková']);
    }

    private function connection(string $user): MonetaConnection
    {
        $connection = new MonetaConnection('Main account', 'sealed-token', null, $user, new \DateTimeImmutable('2026-12-01 10:00:00'));
        $this->em->persist($connection);

        return $connection;
    }

    private function account(MonetaConnection $connection, ?string $owner): MonetaAccount
    {
        $account = new MonetaAccount($connection, Id::generate(), self::IBAN, Currency::of('CZK'), 'Business account', $owner);
        $this->em->persist($account);

        return $account;
    }
}
