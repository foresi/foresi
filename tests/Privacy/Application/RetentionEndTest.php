<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Tests\Privacy\Application;

use Foresi\Audit\Domain\AuditEntry;
use Foresi\Contacts\Application\ArchiveParty;
use Foresi\Contacts\Application\ContactRestricted;
use Foresi\Country\CountryBundle;
use Foresi\Country\Integration\Privacy\CzechRepublic\CzechRetentionRules;
use Foresi\Party\Application\PartyQuery;
use Foresi\Party\Contract\RestrictedContacts;
use Foresi\Party\Domain\Address;
use Foresi\Party\Domain\LegalEntity;
use Foresi\Party\Domain\Party;
use Foresi\Party\Domain\RegistrationNumber;
use Foresi\Party\Domain\VatStatus;
use Foresi\Privacy\Application\Erasure\CountryRetention;
use Foresi\Privacy\Application\Erasure\EraseEndedRetentionDaily;
use Foresi\Privacy\Application\Erasure\ErasurePlan;
use Foresi\Privacy\Application\Erasure\Erasures;
use Foresi\Privacy\Domain\ErasedRecord;
use Foresi\Privacy\Domain\HistoryErasure;
use Foresi\Shared\Contract\Privacy\ErasureResult;
use Foresi\Shared\Contract\Privacy\RecordErasure;
use Foresi\Tests\Privacy\Fixtures\FixtureLetter;
use Foresi\Tests\Privacy\Fixtures\FixtureLetterState;
use Foresi\Tests\Privacy\Support\PrivacyTestCase;
use Symfony\Component\Filesystem\Filesystem;

/**
 * A record the law keeps is retained to the end of its country's period, its
 * contact restricted until then (GDPR Art. 18), and erased by the daily job
 * once the period ends (Art. 17(3)(b) no longer applies).
 */
final class RetentionEndTest extends PrivacyTestCase
{
    private string $copies;

    protected function setUp(): void
    {
        parent::setUp();
        $this->copies = sys_get_temp_dir().'/foresi-privacy-retention-'.bin2hex(random_bytes(4));
        new Filesystem()->mkdir($this->copies);
        $this->letters()->byCountry = true;
    }

    protected function tearDown(): void
    {
        $this->letters()->byCountry = false;
        $this->letters()->keepingAfterEnd = false;
        new Filesystem()->remove($this->copies);
        parent::tearDown();
    }

    public function testACzechFirmKeepsASentLetterTenYearsFromTheEndOfItsYearAndRestrictsTheContactUntilThen(): void
    {
        if (!class_exists(CountryBundle::class)) {
            self::markTestSkipped('The periods are those of the rules of the Country module.');
        }
        $this->firm('CZ');
        $sent = $this->sent();

        $plan = $this->erasures()->erase($this->request('erasure')->id());

        self::assertEquals([RecordErasure::retained('letter', $sent, CzechRetentionRules::LEGAL_BASIS, new \DateTimeImmutable('2036-12-31'))], $this->lettersIn($plan));
        $party = $this->restricted();
        self::assertEquals(new \DateTimeImmutable('2036-12-31'), $party->restrictedUntil());
        self::assertTrue($party->isRestricted(new \DateTimeImmutable('2036-12-31 23:59')), 'Its last day counts.');
        self::assertFalse($party->isRestricted(new \DateTimeImmutable('2037-01-01')));
        self::assertTrue($party->isArchived());
        self::assertSame([$this->jana->id()], $this->contacts()->of([$this->jana->id(), $this->member->user()->id()], new \DateTimeImmutable('2026-12-15')));
        self::assertSame([], $this->contacts()->of([$this->jana->id()], new \DateTimeImmutable('2037-01-01')));
    }

    public function testWithoutTheRulesOfTheFirmsCountryARecordIsKeptWithNoEndAndTheContactRestrictedSo(): void
    {
        $this->firm('SK');
        $sent = $this->sent();

        $plan = $this->erasures()->erase($this->request('erasure')->id());

        self::assertEquals([RecordErasure::retained('letter', $sent, CountryRetention::UNKNOWN_BASIS, null)], $this->lettersIn($plan));
        self::assertNull($this->restricted()->restrictedUntil());
        self::assertTrue($this->restricted()->isRestricted(new \DateTimeImmutable('2126-01-01')));
    }

    public function testWithoutAFirmARecordIsKeptWithNoEnd(): void
    {
        $sent = $this->sent();

        $plan = $this->erasures()->erase($this->request('erasure')->id());

        self::assertEquals([RecordErasure::retained('letter', $sent, CountryRetention::UNKNOWN_BASIS, null)], $this->lettersIn($plan));
    }

    public function testAnErasureThatRetainsNothingRestrictsNoContact(): void
    {
        $this->firm('CZ');
        $this->letter('Dear Jana Example.', $this->jana->id());
        $this->em->flush();

        $this->erasures()->erase($this->request('erasure')->id());

        self::assertFalse($this->party()->isRestricted(new \DateTimeImmutable('2026-12-15')));
        self::assertTrue($this->party()->isArchived(), 'The contact source archives it as before.');
    }

    public function testNoListShowsARestrictedContactUntilItsLastDayHasPassed(): void
    {
        if (!class_exists(CountryBundle::class)) {
            self::markTestSkipped('The periods are those of the rules of the Country module.');
        }
        $this->firm('CZ');
        $this->sent();
        $this->erasures()->erase($this->request('erasure')->id());
        $parties = self::getContainer()->get(PartyQuery::class);

        self::assertSame([], $parties->search('', null, true, 'name', 1)->rows);
        self::assertSame([], $parties->matchingIds('', null, true));
        $this->clock->modify('2036-12-31 23:00');
        self::assertSame([], $parties->matchingIds('', null, true), 'Its last day counts.');
        $this->clock->modify('2037-01-01 00:30');
        self::assertSame([$this->jana->id()], $parties->matchingIds('', null, true));
    }

    public function testARestrictedContactIsNotRestored(): void
    {
        if (!class_exists(CountryBundle::class)) {
            self::markTestSkipped('The periods are those of the rules of the Country module.');
        }
        if (!class_exists(ArchiveParty::class)) {
            self::markTestSkipped('Contacts restores a contact.');
        }
        $this->firm('CZ');
        $this->sent();
        $this->erasures()->erase($this->request('erasure')->id());

        try {
            self::getContainer()->get(ArchiveParty::class)->restore([$this->restricted()]);
            self::fail('A restricted contact was restored.');
        } catch (ContactRestricted $refused) {
            self::assertSame(['contact_restricted', ['party_id' => $this->jana->id()]], [$refused->reason(), $refused->details()]);
            self::assertNull($refused->field());
            self::assertSame(\Foresi\Shared\Contract\RefusalKind::Conflict, $refused->kind());
            self::assertStringContainsString('cannot be restored', $refused->getMessage());
        }
        self::assertTrue($this->restricted()->isArchived());
    }

    public function testWhenThePeriodEndsTheRecordAndItsHistoryAreErasedAndTheContactNoLongerRestricted(): void
    {
        if (!class_exists(CountryBundle::class)) {
            self::markTestSkipped('The periods are those of the rules of the Country module.');
        }
        $this->firm('CZ');
        file_put_contents($this->copies.'/sent.txt', 'sent');
        $sent = $this->sent($this->copies.'/sent.txt');
        $request = $this->request('erasure');
        $this->erasures()->erase($request->id());

        self::assertSame(0, $this->erasures()->eraseEndedRetention(new \DateTimeImmutable('2036-12-31')), 'Not on its last day.');
        $this->clock->modify('2037-01-01 03:00');
        $job = new EraseEndedRetentionDaily($this->erasures(), $this->clock);
        $job->run(null);

        $letter = $this->letterOf($sent);
        self::assertSame(['[erased]', '[erased]', null], [$letter->sender->displayName, $letter->sender->address->street, $letter->copyPath]);
        self::assertFileDoesNotExist($this->copies.'/sent.txt', 'Its file goes once the erasure is stored.');
        $plan = $this->erasures()->plan($request->id());
        self::assertEquals([RecordErasure::erased('letter', $sent)], $this->lettersIn($plan), 'The ledger shows what was done last.');
        self::assertSame([ErasureResult::Retained, ErasureResult::Erased], array_map(static fn (ErasedRecord $record): ErasureResult => $record->result(), $this->em->getRepository(ErasedRecord::class)->findBy(['recordId' => $sent], ['erasedAt' => 'ASC'])));
        $created = $this->em->getRepository(AuditEntry::class)->findOneBy(['entityId' => $sent, 'action' => 'created']);
        self::assertInstanceOf(AuditEntry::class, $created);
        self::assertSame([null, '[erased]'], $created->changes()['sender.displayName']);
        $redactions = $this->em->getRepository(HistoryErasure::class)->findBy(['entityId' => $sent]);
        self::assertNotSame([], $redactions);
        self::assertSame([null], array_values(array_unique(array_map(static fn (HistoryErasure $redaction): ?string => $redaction->erasedBy(), $redactions))), 'The application erased it, nobody signed in.');
        self::assertFalse($this->restricted()->isRestricted(new \DateTimeImmutable('2037-01-01')));
        self::assertSame(0, $this->erasures()->eraseEndedRetention(new \DateTimeImmutable('2037-01-02')), 'Erased once.');
        self::assertSame(['privacy-retention-end', '2037-01-01'], [$job->name(), $job->period(new \DateTimeImmutable('2037-01-01 04:00'), new \DateTimeZone('UTC'))]);
    }

    public function testTheJobErasesRequestByRequestUnderEachErasuresCorrelationAndCountsWhatItErased(): void
    {
        if (!class_exists(CountryBundle::class)) {
            self::markTestSkipped('The periods are those of the rules of the Country module.');
        }
        $this->firm('CZ');
        $janas = $this->sent();
        $jana = $this->request('erasure');
        $this->erasures()->erase($jana->id());
        $members = $this->letter('Sent by Morgan.', null, $this->member->user()->id());
        $members->state = FixtureLetterState::Sent;
        $this->em->flush();
        $member = $this->request('erasure', false, $this->member->user()->id());
        $this->erasures()->erase($member->id());
        $this->clock->modify('2037-01-01 03:00');

        self::assertSame(2, $this->erasures()->eraseEndedRetention(new \DateTimeImmutable('2037-01-01')));

        foreach ([[$janas, $jana], [$members->id, $member]] as [$letter, $request]) {
            $updated = $this->em->getRepository(AuditEntry::class)->findOneBy(['entityId' => $letter, 'action' => 'updated'], ['occurredAt' => 'DESC']);
            self::assertInstanceOf(AuditEntry::class, $updated);
            self::assertSame(Erasures::CORRELATION.$request->id(), $updated->correlationId());
        }
    }

    public function testARecordAModuleStillKeepsWhenItsPeriodEndsIsNotCountedAndStaysKept(): void
    {
        if (!class_exists(CountryBundle::class)) {
            self::markTestSkipped('The periods are those of the rules of the Country module.');
        }
        $this->firm('CZ');
        $sent = $this->sent();
        $request = $this->request('erasure');
        $this->erasures()->erase($request->id());
        $this->letters()->keepingAfterEnd = true;

        self::assertSame(0, $this->erasures()->eraseEndedRetention(new \DateTimeImmutable('2037-01-01')));

        self::assertSame([ErasureResult::Retained, ErasureResult::Retained], array_map(static fn (ErasedRecord $record): ErasureResult => $record->result(), $this->em->getRepository(ErasedRecord::class)->findBy(['recordId' => $sent])));
        self::assertSame('Jana Example', $this->letterOf($sent)->sender->displayName);
    }

    public function testARecordOfAModuleNoLongerInstalledIsLeftAsTheLedgerHasIt(): void
    {
        if (!class_exists(CountryBundle::class)) {
            self::markTestSkipped('The periods are those of the rules of the Country module.');
        }
        $this->firm('CZ');
        $sent = $this->sent();
        $request = $this->request('erasure');
        $this->erasures()->erase($request->id());
        $this->em->persist(ErasedRecord::of($request->id(), 'gone', RecordErasure::retained('thing', 't1', 'A law', new \DateTimeImmutable('2026-01-01')), new \DateTimeImmutable('2016-01-01')));
        $this->em->flush();

        self::assertSame(1, $this->erasures()->eraseEndedRetention(new \DateTimeImmutable('2037-01-01')), 'The records of the modules still installed are erased.');
        self::assertCount(1, $this->em->getRepository(ErasedRecord::class)->findBy(['recordId' => 't1']));
        self::assertSame('[erased]', $this->letterOf($sent)->sender->displayName);
    }

    public function testARetentionPeriodEndsOnTheLastDayOfItsYearsAfterTheYearOfTheRecord(): void
    {
        if (!class_exists(CountryBundle::class)) {
            self::markTestSkipped('The periods are those of the rules of the Country module.');
        }
        $period = new CzechRetentionRules()->period(\Foresi\Privacy\Contract\RetainedDocument::Payment);

        self::assertSame(['CZ', 10], [new CzechRetentionRules()->country(), $period->years]);
        self::assertEquals(new \DateTimeImmutable('2036-12-31'), $period->until(new \DateTimeImmutable('2026-01-01 08:30')));
        self::assertEquals(new \DateTimeImmutable('2036-12-31'), $period->until(new \DateTimeImmutable('2026-12-31 23:00')));
    }

    /**
     * @return list<RecordErasure>
     */
    private function lettersIn(ErasurePlan $plan): array
    {
        foreach ($plan->modules as $module) {
            if ('tests' === $module->module) {
                return $module->records;
            }
        }
        self::fail('The plan has no letters.');
    }

    private function firm(string $country): void
    {
        $this->em->persist(new LegalEntity('Example Firm', new RegistrationNumber('CZ', '12345679'), null, new Address('Example Street 1', 'Example City', '100 00', $country), VatStatus::NotRegistered, ''));
        $this->em->flush();
    }

    private function sent(?string $copy = null): string
    {
        $sent = $this->letter('Sent to Jana Example.', $this->jana->id(), null, $copy);
        $sent->state = FixtureLetterState::Sent;
        $this->em->flush();

        return $sent->id;
    }

    private function restricted(): Party
    {
        $this->em->clear();

        return $this->party();
    }

    private function party(): Party
    {
        $party = $this->em->find(Party::class, $this->jana->id());
        self::assertInstanceOf(Party::class, $party);

        return $party;
    }

    private function letterOf(string $id): FixtureLetter
    {
        $this->em->clear();
        $letter = $this->em->find(FixtureLetter::class, $id);
        self::assertInstanceOf(FixtureLetter::class, $letter);

        return $letter;
    }

    private function contacts(): RestrictedContacts
    {
        return self::getContainer()->get(RestrictedContacts::class);
    }

    private function erasures(): Erasures
    {
        return self::getContainer()->get(Erasures::class);
    }
}
