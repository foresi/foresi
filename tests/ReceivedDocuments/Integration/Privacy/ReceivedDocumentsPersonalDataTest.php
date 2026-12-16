<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Tests\ReceivedDocuments\Integration\Privacy;

use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use Foresi\Attachment\Application\AttachmentFiles;
use Foresi\Attachment\Application\Attachments;
use Foresi\Attachment\Domain\Attachment;
use Foresi\Country\CountryBundle;
use Foresi\Country\Integration\Privacy\CzechRepublic\CzechRetentionRules;
use Foresi\Mail\Domain\InboundAddress;
use Foresi\Mail\Domain\InboundChannel;
use Foresi\Mail\Domain\MailMessage;
use Foresi\Party\Domain\Address;
use Foresi\Party\Domain\LegalEntity;
use Foresi\Party\Domain\Party;
use Foresi\Party\Domain\PartyKind;
use Foresi\Party\Domain\RegistrationNumber;
use Foresi\Party\Domain\VatStatus;
use Foresi\Privacy\Contract\PersonalValues;
use Foresi\Privacy\Contract\RecordValues;
use Foresi\Privacy\Contract\Retention;
use Foresi\ReceivedDocuments\Contract\Reading\ReadField;
use Foresi\ReceivedDocuments\Contract\Reading\Reading;
use Foresi\ReceivedDocuments\Contract\Reading\ReadValue;
use Foresi\ReceivedDocuments\Domain\DocumentReading;
use Foresi\ReceivedDocuments\Domain\MailIntake;
use Foresi\ReceivedDocuments\Domain\PaymentMethod;
use Foresi\ReceivedDocuments\Domain\PurchaseTaxTreatment;
use Foresi\ReceivedDocuments\Domain\ReceivedDocument;
use Foresi\ReceivedDocuments\Domain\ReceivedDocumentContent;
use Foresi\ReceivedDocuments\Domain\ReceivedDocumentKind;
use Foresi\ReceivedDocuments\Domain\ReceivedDocumentLineInput;
use Foresi\ReceivedDocuments\Domain\ReceivedDocumentPayment;
use Foresi\ReceivedDocuments\Domain\SupplierSnapshot;
use Foresi\ReceivedDocuments\Domain\VatRate;
use Foresi\ReceivedDocuments\Domain\VatRecapLine;
use Foresi\ReceivedDocuments\Integration\Privacy\ReceivedDocumentsPersonalData;
use Foresi\Shared\Contract\Privacy\DataSubject;
use Foresi\Shared\Contract\Privacy\ErasureContext;
use Foresi\Shared\Contract\Privacy\ErasureOutcome;
use Foresi\Shared\Contract\Privacy\FoundBy;
use Foresi\Shared\Contract\Privacy\FoundRecord;
use Foresi\Shared\Contract\Privacy\FoundRecords;
use Foresi\Shared\Contract\Privacy\RecordErasure;
use Foresi\Shared\Domain\Currency;
use Foresi\Shared\Domain\Id;
use Foresi\Shared\Domain\Money;
use Foresi\Tests\Support\Privacy\InMemoryPersonalDataExport;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Clock\Clock;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Clock\NativeClock;

/**
 * Jana Nováková supplies the firm as a contact and works in it as a user. The
 * received documents, payments and mails about her are found, each for its
 * reason, and those of another supplier and another user are not. The firm is
 * Czech: what the law keeps is kept ten years from the end of its year.
 */
final class ReceivedDocumentsPersonalDataTest extends KernelTestCase
{
    private const string HASH = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';

    private EntityManagerInterface $em;
    private MockClock $clock;
    private ReceivedDocumentsPersonalData $source;
    private Party $jana;
    private Party $company;
    private string $janaUser;
    private string $otherUser;
    private InboundAddress $address;
    /** @var list<string> */
    private array $paths = [];

    protected function setUp(): void
    {
        self::bootKernel();
        $this->em = self::getContainer()->get('doctrine.orm.entity_manager');
        $tool = new SchemaTool($this->em);
        $metadata = $this->em->getMetadataFactory()->getAllMetadata();
        $tool->dropSchema($metadata);
        $tool->createSchema($metadata);
        $this->clock = new MockClock('2026-12-10 09:00:00', 'UTC');
        Clock::set($this->clock);
        // Built here, as nothing asks the sources before the Privacy module does.
        $container = self::getContainer();
        $this->source = new ReceivedDocumentsPersonalData($this->em, $container->get(RecordValues::class), $container->get(Attachments::class), $container->get(AttachmentFiles::class), $container->get(PersonalValues::class), $container->get(Retention::class));
        $this->em->persist(new LegalEntity('Example Firm', new RegistrationNumber('CZ', '12345679'), null, new Address('Example Street 1', 'Example City', '100 00', 'CZ'), VatStatus::NotRegistered, ''));

        $this->jana = new Party(PartyKind::Person, 'Jana Nováková', null, null, '');
        $this->company = new Party(PartyKind::Company, 'Supplier Example s.r.o.', new RegistrationNumber('CZ', '87654321'), null, '');
        $this->em->persist($this->jana);
        $this->em->persist($this->company);
        $this->janaUser = Id::generate();
        $this->otherUser = Id::generate();
        $this->address = new InboundAddress('received_documents', $this->otherUser, 'Purchases', self::HASH, null, $this->clock->now());
        $this->em->persist($this->address);
        $this->em->flush();
    }

    protected function tearDown(): void
    {
        foreach ($this->paths as $path) {
            @unlink($path);
        }
        Clock::set(new NativeClock());
        parent::tearDown();
    }

    public function testFindsTheDocumentsOfTheSupplierWithTheirLinesAndReading(): void
    {
        $supplied = $this->document($this->jana, 'Jana Nováková', $this->otherUser, ['Consulting', 'Travel']);
        $reading = new DocumentReading($supplied, 1, $this->clock->now());
        $this->em->persist($reading);
        $again = $this->document($this->jana, 'Jana Nováková', $this->otherUser);
        $other = $this->document($this->company, 'Supplier Example s.r.o.', $this->otherUser, ['Paper']);
        $this->em->persist(new DocumentReading($other, 1, $this->clock->now()));
        $this->em->flush();

        $found = $this->source->find($this->jana());

        self::assertEquals($this->sorted([
            new FoundRecord('received_document', $supplied->id(), FoundBy::Contact),
            new FoundRecord('received_document', $again->id(), FoundBy::Contact),
            new FoundRecord('received_document_line', $supplied->lines()[0]->id(), FoundBy::Contact),
            new FoundRecord('received_document_line', $supplied->lines()[1]->id(), FoundBy::Contact),
            new FoundRecord('received_document_reading', $supplied->id(), FoundBy::Contact),
        ]), $this->sorted($found->all()));
    }

    public function testFindsTheDocumentsTheUserCreatedRecordedOrTrashed(): void
    {
        $created = $this->document($this->company, 'Supplier Example s.r.o.', $this->janaUser);
        $recorded = $this->document($this->company, 'Supplier Example s.r.o.', $this->otherUser);
        $trashed = $this->document($this->company, 'Supplier Example s.r.o.', $this->otherUser);
        $trashed->trash($this->clock->now(), $this->janaUser, 'A duplicate');
        $this->document($this->company, 'Supplier Example s.r.o.', $this->otherUser);
        $this->em->flush();
        $this->em->getConnection()->executeStatement('UPDATE received_document SET recorded_by = ? WHERE id = ?', [$this->janaUser, $recorded->id()]);

        $found = $this->source->find(new DataSubject([], [$this->janaUser]));

        self::assertEquals($this->sorted([
            new FoundRecord('received_document', $created->id(), FoundBy::User),
            new FoundRecord('received_document', $recorded->id(), FoundBy::User),
            new FoundRecord('received_document', $trashed->id(), FoundBy::User),
        ]), $this->sorted($found->all()));
    }

    public function testFindsTheDocumentsThatMentionThePerson(): void
    {
        $named = $this->document(null, 'JANA Nováková', $this->otherUser);
        $reason = $this->document($this->company, 'Supplier Example s.r.o.', $this->otherUser);
        $reason->trash($this->clock->now(), $this->otherUser, 'Sent again by jana.novakova@example.com');
        $line = $this->document($this->company, 'Supplier Example s.r.o.', $this->otherUser, ['Training of Jana Nováková', 'Room']);
        $read = $this->document($this->company, 'Supplier Example s.r.o.', $this->otherUser);
        $reading = new DocumentReading($read, 1, $this->clock->now());
        $reading->finish(new Reading([new ReadValue(ReadField::SupplierName, 'Jana Nováková', 'text')]), [], [], [], $this->clock->now());
        $this->em->persist($reading);
        $quiet = $this->document($this->company, 'Supplier Example s.r.o.', $this->otherUser, ['Jan Novák']);
        $this->em->persist(new DocumentReading($quiet, 1, $this->clock->now()));
        $this->em->flush();

        $found = $this->source->find($this->jana(parties: [Id::generate()], users: []));

        self::assertEquals($this->sorted([
            new FoundRecord('received_document', $named->id(), FoundBy::Mention),
            new FoundRecord('received_document', $reason->id(), FoundBy::Mention),
            new FoundRecord('received_document', $line->id(), FoundBy::Mention),
            new FoundRecord('received_document_line', $line->lines()[0]->id(), FoundBy::Mention),
            new FoundRecord('received_document_line', $line->lines()[1]->id(), FoundBy::Mention),
            new FoundRecord('received_document', $read->id(), FoundBy::Mention),
            new FoundRecord('received_document_reading', $read->id(), FoundBy::Mention),
        ]), $this->sorted($found->all()));
    }

    public function testAContactKeepsTheFirstReasonOfADocumentFoundForSeveral(): void
    {
        $document = $this->document($this->jana, 'Jana Nováková', $this->janaUser, ['Consulting by Jana Nováková']);
        $this->em->flush();

        $found = $this->source->find($this->jana());

        self::assertCount(2, $found);
        self::assertSame(FoundBy::Contact, $found->of('received_document')[0]->by);
        self::assertSame($document->id(), $found->of('received_document')[0]->id);
        self::assertSame(FoundBy::Contact, $found->of('received_document_line')[0]->by);
    }

    public function testFindsThePaymentsTheUserRecorded(): void
    {
        $document = $this->document($this->company, 'Supplier Example s.r.o.', $this->otherUser);
        $theirs = new ReceivedDocumentPayment($document, $this->clock->now(), Money::of('100', Currency::of('CZK')), PaymentMethod::Card, null, $this->janaUser, $this->clock->now());
        $this->em->persist($theirs);
        $this->em->persist(new ReceivedDocumentPayment($document, $this->clock->now(), Money::of('21', Currency::of('CZK')), PaymentMethod::Cash, null, $this->otherUser, $this->clock->now()));
        $this->em->flush();

        $found = $this->source->find(new DataSubject([], [$this->janaUser]));

        self::assertEquals([new FoundRecord('received_document_payment', $theirs->id(), FoundBy::User)], $found->all());
    }

    public function testFindsTheMailsOfTheOwnerTheSenderAndTheMentionedAttachments(): void
    {
        $owned = $this->intake($this->janaUser, 'office@example.com');
        $sent = $this->intake($this->otherUser, 'Jana.Novakova@Example.com');
        $skipped = $this->intake($this->otherUser, 'office@example.com', [['name' => 'Jana Nováková CV.pdf', 'reason' => 'not_a_document']]);
        $this->intake($this->otherUser, 'office@example.com', [['name' => 'Price list.pdf', 'reason' => 'not_a_document']]);
        $this->em->flush();

        $found = $this->source->find($this->jana(parties: []));

        self::assertEquals($this->sorted([
            new FoundRecord('received_document_mail_intake', $owned->id(), FoundBy::User),
            new FoundRecord('received_document_mail_intake', $sent->id(), FoundBy::EmailAddress),
            new FoundRecord('received_document_mail_intake', $skipped->id(), FoundBy::Mention),
        ]), $this->sorted($found->all()));
    }

    public function testFindsNothingOfOthers(): void
    {
        $this->document($this->company, 'Supplier Example s.r.o.', $this->otherUser, ['Paper']);
        $this->intake($this->otherUser, 'office@example.com');
        $this->em->flush();

        self::assertTrue($this->source->find($this->jana())->isEmpty());
        self::assertTrue($this->source->find(new DataSubject(['not a uuid'], ['not a uuid either']))->isEmpty());
    }

    public function testExportsTheRecordsAndTheFilesOfTheDocuments(): void
    {
        // The file of the first document is gone from the store; the export goes on to the next.
        $missing = $this->document($this->jana, 'Jana Nováková', $this->otherUser);
        $gone = $this->attach($missing, 'Gone.pdf');
        $document = $this->document($this->jana, 'Jana Nováková', $this->otherUser, ['Consulting']);
        $reading = new DocumentReading($document, 1, $this->clock->now());
        $this->em->persist($reading);
        $file = $this->attach($document, 'Invoice of Jana.pdf');
        $other = $this->document($this->company, 'Supplier Example s.r.o.', $this->otherUser);
        $this->attach($other, 'Paper.pdf');
        $payment = new ReceivedDocumentPayment($document, $this->clock->now(), Money::of('100', Currency::of('CZK')), PaymentMethod::Card, null, $this->janaUser, $this->clock->now());
        $this->em->persist($payment);
        $intake = $this->intake($this->janaUser, 'office@example.com');
        $this->em->flush();
        unlink($gone['path']);
        $this->em->clear();
        $subject = $this->jana();
        $export = new InMemoryPersonalDataExport();

        $this->source->export($subject, $this->source->find($subject), $export);

        self::assertSame(['received_document', 'received_document_line', 'received_document_reading', 'received_document_payment', 'received_document_mail_intake'], array_keys($export->records));
        self::assertEqualsCanonicalizing([$document->id(), $missing->id()], array_keys($export->records['received_document']));
        $supplier = $export->valuesOf('received_document', $document->id())['supplier'] ?? null;
        self::assertIsArray($supplier);
        self::assertSame('Jana Nováková', $supplier['name'] ?? null);
        self::assertSame($this->jana->id(), $export->valuesOf('received_document', $document->id())['supplier_party_id'] ?? null);
        self::assertSame('Consulting', $export->valuesOf('received_document_line', $document->lines()[0]->id())['text'] ?? null);
        self::assertSame($document->id(), $export->valuesOf('received_document_reading', $document->id())['document_id'] ?? null);
        self::assertSame($this->janaUser, $export->valuesOf('received_document_payment', $payment->id())['created_by'] ?? null);
        self::assertSame($this->janaUser, $export->valuesOf('received_document_mail_intake', $intake->id())['owner_user_id'] ?? null);
        self::assertSame([['record' => 'received_document', 'id' => $file['id'], 'name' => 'Invoice of Jana.pdf', 'path' => $file['path']]], $export->files);
    }

    public function testErasureKeepsARecordedDocumentWithItsLinesReadingFileAndPaymentsUnchanged(): void
    {
        if (!class_exists(CountryBundle::class)) {
            self::markTestSkipped('The periods are those of the rules of the Country module.');
        }
        $document = $this->document($this->jana, 'Jana Nováková', $this->janaUser, ['Consulting by Jana Nováková', 'Travel']);
        $reading = new DocumentReading($document, 1, $this->clock->now());
        $reading->finish(new Reading([new ReadValue(ReadField::SupplierName, 'Jana Nováková', 'text')]), [], [], [], $this->clock->now());
        $this->em->persist($reading);
        $file = $this->attach($document, 'Invoice of Jana.pdf');
        $payment = new ReceivedDocumentPayment($document, $this->clock->now(), Money::of('100', Currency::of('CZK')), PaymentMethod::Card, null, $this->janaUser, $this->clock->now());
        $this->em->persist($payment);
        $this->em->flush();
        $this->record($document);
        $found = $this->source->find($this->jana());
        $before = $this->rows();
        $this->em->clear();

        [$outcome, $context] = $this->erase($found);

        self::assertEquals($this->sorted([
            new FoundRecord('received_document', $document->id(), FoundBy::Contact),
            new FoundRecord('received_document_line', $document->lines()[0]->id(), FoundBy::Contact),
            new FoundRecord('received_document_line', $document->lines()[1]->id(), FoundBy::Contact),
            new FoundRecord('received_document_reading', $document->id(), FoundBy::Contact),
            new FoundRecord('received_document_payment', $payment->id(), FoundBy::User),
        ]), $this->sorted($found->all()));
        self::assertCount(5, $outcome->retained());
        foreach ($outcome->retained() as $retained) {
            self::assertSame(CzechRetentionRules::LEGAL_BASIS, $retained->legalBasis);
            self::assertEquals(new \DateTimeImmutable('2036-12-31'), $retained->retainedUntil);
        }
        self::assertSame($before, $this->rows());
        self::assertSame([], $context->workAfterwards());
        self::assertFileExists($file['path']);
    }

    public function testErasureKeepsADocumentFromTheLaterOfItsIssueAndTaxableSupplyDatesAndAPaymentFromTheDayItWasPaid(): void
    {
        if (!class_exists(CountryBundle::class)) {
            self::markTestSkipped('The periods are those of the rules of the Country module.');
        }
        $supplied = $this->document($this->jana, 'Jana Nováková', $this->otherUser, ['Consulting', 'Travel']);
        $this->em->persist(new DocumentReading($supplied, 1, $this->clock->now()));
        $issuedLater = $this->document($this->jana, 'Jana Nováková', $this->otherUser);
        $undated = $this->document($this->jana, 'Jana Nováková', $this->otherUser);
        $payment = new ReceivedDocumentPayment($undated, new \DateTimeImmutable('2027-01-05'), Money::of('100', Currency::of('CZK')), PaymentMethod::Card, null, $this->janaUser, $this->clock->now());
        $this->em->persist($payment);
        $this->em->flush();
        $connection = $this->em->getConnection();
        $dates = 'UPDATE received_document SET issue_date = ?, tax_point_date = ? WHERE id = ?';
        $connection->executeStatement($dates, ['2026-12-30', '2027-01-02', $supplied->id()]);
        $connection->executeStatement($dates, ['2027-01-03', '2026-12-28', $issuedLater->id()]);
        $connection->executeStatement($dates, [null, null, $undated->id()]);
        foreach ([$supplied, $issuedLater, $undated] as $document) {
            $this->record($document);
        }
        $gone = Id::generate();

        [$outcome] = $this->erase(new FoundRecords(
            new FoundRecord('received_document', $supplied->id(), FoundBy::Contact),
            new FoundRecord('received_document_line', $supplied->lines()[0]->id(), FoundBy::Contact),
            new FoundRecord('received_document_reading', $supplied->id(), FoundBy::Contact),
            new FoundRecord('received_document', $issuedLater->id(), FoundBy::Contact),
            new FoundRecord('received_document', $undated->id(), FoundBy::Contact),
            new FoundRecord('received_document_payment', $payment->id(), FoundBy::User),
            new FoundRecord('received_document_payment', $gone, FoundBy::User),
        ));

        $basis = CzechRetentionRules::LEGAL_BASIS;
        $later = new \DateTimeImmutable('2037-12-31');
        self::assertEquals(new ErasureOutcome(
            RecordErasure::retained('received_document', $supplied->id(), $basis, $later),
            RecordErasure::retained('received_document_line', $supplied->lines()[0]->id(), $basis, $later),
            RecordErasure::retained('received_document_reading', $supplied->id(), $basis, $later),
            RecordErasure::retained('received_document', $issuedLater->id(), $basis, $later),
            RecordErasure::retained('received_document', $undated->id(), $basis, null),
            RecordErasure::retained('received_document_payment', $payment->id(), $basis, $later),
            RecordErasure::deleted('received_document_payment', $gone),
        ), $outcome);
    }

    public function testWhenItsPeriodEndsADocumentThePersonSuppliedLosesTheirValuesAndFilesAndAnotherTheirNames(): void
    {
        $theirs = $this->document($this->jana, 'Jana Nováková', $this->otherUser, ['Consulting by Jana Nováková', 'Travel']);
        $reading = new DocumentReading($theirs, 1, $this->clock->now());
        $reading->finish(new Reading([new ReadValue(ReadField::SupplierName, 'Jana Nováková', 'text')]), [], [], [], $this->clock->now());
        $this->em->persist($reading);
        $file = $this->attach($theirs, 'Invoice of Jana.pdf');
        $other = $this->document($this->company, 'Supplier Example s.r.o.', $this->janaUser, ['Training of Jana Nováková', 'Room']);
        $otherFile = $this->attach($other, 'Training.pdf');
        $payment = new ReceivedDocumentPayment($other, $this->clock->now(), Money::of('100', Currency::of('CZK')), PaymentMethod::Card, null, $this->janaUser, $this->clock->now());
        $this->em->persist($payment);
        $nobodys = $this->document(null, 'Someone Example', $this->otherUser, ['Course of Jana Nováková']);
        $this->em->flush();
        $this->em->getConnection()->executeStatement("UPDATE received_document SET supplier_registration_number = '12345679', supplier_vat_id = 'CZ12345679', deleted_reason = 'Paid twice to Jana Nováková' WHERE id = ?", [$theirs->id()]);
        $this->record($theirs);
        $this->record($other);
        $this->record($nobodys);
        $before = $this->em->getConnection()->fetchAllAssociative('SELECT * FROM received_document_payment');
        $gone = Id::generate();
        $context = new ErasureContext(Id::generate(), $this->clock->now(), retentionEnded: true);

        $outcome = $this->em->wrapInTransaction(function () use ($theirs, $other, $nobodys, $payment, $gone, $context): ErasureOutcome {
            $outcome = $this->source->erase(new DataSubject([$this->jana->id()], [$this->janaUser]), new FoundRecords(
                new FoundRecord('received_document', $nobodys->id(), FoundBy::Contact),
                new FoundRecord('received_document_line', $nobodys->lines()[0]->id(), FoundBy::Contact),
                new FoundRecord('received_document', $theirs->id(), FoundBy::Contact),
                new FoundRecord('received_document_line', $theirs->lines()[0]->id(), FoundBy::Contact),
                new FoundRecord('received_document_line', $theirs->lines()[1]->id(), FoundBy::Contact),
                new FoundRecord('received_document_reading', $theirs->id(), FoundBy::Contact),
                new FoundRecord('received_document', $other->id(), FoundBy::Contact),
                new FoundRecord('received_document_line', $other->lines()[0]->id(), FoundBy::Contact),
                new FoundRecord('received_document_payment', $payment->id(), FoundBy::Contact),
                new FoundRecord('received_document', $gone, FoundBy::Contact),
                new FoundRecord('received_document_payment', $gone, FoundBy::Contact),
            ), $context);
            $this->em->flush();

            return $outcome;
        });
        $this->em->clear();

        self::assertSame([
            ['received_document', $nobodys->id(), 'erased'],
            ['received_document_line', $nobodys->lines()[0]->id(), 'erased'],
            ['received_document', $theirs->id(), 'erased'],
            ['received_document_line', $theirs->lines()[0]->id(), 'erased'],
            ['received_document_line', $theirs->lines()[1]->id(), 'erased'],
            ['received_document_reading', $theirs->id(), 'erased'],
            ['received_document', $other->id(), 'erased'],
            ['received_document_line', $other->lines()[0]->id(), 'erased'],
            ['received_document_payment', $payment->id(), 'erased'],
            ['received_document', $gone, 'deleted'],
            ['received_document_payment', $gone, 'deleted'],
        ], $this->results($outcome));
        $connection = $this->em->getConnection();
        self::assertSame(
            ['supplier_name' => '[erased]', 'supplier_registration_number' => null, 'supplier_vat_id' => null, 'supplier_address_street' => '[erased]', 'supplier_address_city' => '[erased]', 'supplier_address_postal_code' => '[erased]', 'supplier_address_country_code' => 'CZ', 'deleted_reason' => 'Paid twice to [erased]', 'original_attachment_id' => null, 'state' => 'recorded'],
            $connection->fetchAssociative('SELECT supplier_name, supplier_registration_number, supplier_vat_id, supplier_address_street, supplier_address_city, supplier_address_postal_code, supplier_address_country_code, deleted_reason, original_attachment_id, state FROM received_document WHERE id = ?', [$theirs->id()]),
        );
        self::assertSame(['Someone Example', 'Course of [erased]'], [$connection->fetchOne('SELECT supplier_name FROM received_document WHERE id = ?', [$nobodys->id()]), $connection->fetchOne('SELECT text FROM received_document_line WHERE document_id = ?', [$nobodys->id()])]);
        self::assertSame(['Consulting by [erased]', 'Travel'], $connection->fetchFirstColumn('SELECT text FROM received_document_line WHERE document_id = ? ORDER BY position', [$theirs->id()]));
        $values = $connection->fetchOne('SELECT read_values FROM received_document_reading WHERE document_id = ?', [$theirs->id()]);
        self::assertIsString($values);
        self::assertStringContainsString('[erased]', $values);
        self::assertStringNotContainsStringIgnoringCase('Nov', $values);
        self::assertSame(
            ['supplier_name' => 'Supplier Example s.r.o.', 'supplier_address_street' => 'Example Street 1', 'original_attachment_id' => $otherFile['id']],
            $connection->fetchAssociative('SELECT supplier_name, supplier_address_street, original_attachment_id FROM received_document WHERE id = ?', [$other->id()]),
        );
        self::assertSame(['Training of [erased]', 'Room'], $connection->fetchFirstColumn('SELECT text FROM received_document_line WHERE document_id = ? ORDER BY position', [$other->id()]));
        self::assertSame($before, $connection->fetchAllAssociative('SELECT * FROM received_document_payment'));
        self::assertSame([$otherFile['id']], $connection->fetchFirstColumn('SELECT id FROM attachment'));
        self::assertFileExists($file['path'], 'A file goes only once the erasure is stored.');
        self::assertCount(1, $context->workAfterwards());

        foreach ($context->workAfterwards() as $work) {
            $work();
        }

        self::assertFileDoesNotExist($file['path']);
        self::assertFileExists($otherFile['path']);
    }

    public function testWhenItsPeriodEndsTheDocumentsOfAnotherSupplierKeepTheirFiles(): void
    {
        $other = $this->document($this->company, 'Supplier Example s.r.o.', $this->janaUser);
        $file = $this->attach($other, 'Paper.pdf');
        $this->em->flush();
        $this->record($other);
        $context = new ErasureContext(Id::generate(), $this->clock->now(), retentionEnded: true);

        $outcome = $this->source->erase(new DataSubject([$this->jana->id()], [$this->janaUser]), new FoundRecords(new FoundRecord('received_document', $other->id(), FoundBy::Contact)), $context);
        $this->em->flush();

        self::assertSame([['received_document', $other->id(), 'erased']], $this->results($outcome));
        self::assertSame([], $context->workAfterwards());
        self::assertSame([$file['id']], $this->em->getConnection()->fetchFirstColumn('SELECT id FROM attachment'));
    }

    public function testWhenItsPeriodEndsItRefusesARecordItNeverRetains(): void
    {
        $this->expectException(\LogicException::class);
        $this->expectExceptionMessageIsOrContains('Received documents retain no record "received_document_mail_intake".');

        $this->source->erase($this->jana(), new FoundRecords(new FoundRecord('received_document_mail_intake', Id::generate(), FoundBy::Contact)), new ErasureContext(Id::generate(), $this->clock->now(), retentionEnded: true));
    }

    public function testErasureDeletesTheDraftsThePersonSuppliedWithTheirFilesAfterwards(): void
    {
        $theirs = $this->document($this->jana, 'Jana Nováková', $this->otherUser, ['Consulting', 'Travel']);
        $this->em->persist(new DocumentReading($theirs, 1, $this->clock->now()));
        $file = $this->attach($theirs, 'Invoice of Jana.pdf');
        $named = $this->document(null, 'JANA Nováková ', $this->otherUser);
        $namedFile = $this->attach($named, 'Scan.pdf');
        $other = $this->document($this->company, 'Supplier Example s.r.o.', $this->otherUser, ['Paper']);
        $otherFile = $this->attach($other, 'Paper.pdf');
        $this->em->flush();
        $found = $this->source->find($this->jana());
        $this->em->clear();

        [$outcome, $context] = $this->erase($found);

        self::assertSame($this->sortedResults([
            ['received_document', $theirs->id(), 'deleted'],
            ['received_document_line', $theirs->lines()[0]->id(), 'deleted'],
            ['received_document_line', $theirs->lines()[1]->id(), 'deleted'],
            ['received_document_reading', $theirs->id(), 'deleted'],
            ['received_document', $named->id(), 'deleted'],
        ]), $this->sortedResults($this->results($outcome)));
        $connection = $this->em->getConnection();
        self::assertSame([$other->id()], $connection->fetchFirstColumn('SELECT id FROM received_document'));
        self::assertCount(1, $connection->fetchFirstColumn('SELECT id FROM received_document_line'));
        self::assertSame([], $connection->fetchFirstColumn('SELECT document_id FROM received_document_reading'));
        self::assertSame([$otherFile['id']], $connection->fetchFirstColumn('SELECT id FROM attachment'));
        self::assertFileExists($file['path'], 'A file goes only once the erasure is stored.');
        self::assertFileExists($namedFile['path']);

        foreach ($context->workAfterwards() as $work) {
            $work();
        }

        self::assertFileDoesNotExist($file['path']);
        self::assertFileDoesNotExist($namedFile['path']);
        self::assertFileExists($otherFile['path']);
    }

    public function testErasureDeletesTheDraftOfTheContactWhateverItsSupplierIsCalledAndKeepsADraftOfNobodyThatMentionsThem(): void
    {
        $theirs = $this->document($this->jana, 'Example Trading', $this->otherUser);
        $nobodys = $this->document(null, 'Someone Example', $this->otherUser, ['Training of Jana Nováková']);
        $this->em->flush();
        $found = $this->source->find($this->jana());
        $this->em->clear();

        [$outcome] = $this->erase($found);

        self::assertSame($this->sortedResults([
            ['received_document', $theirs->id(), 'deleted'],
            ['received_document', $nobodys->id(), 'erased'],
            ['received_document_line', $nobodys->lines()[0]->id(), 'erased'],
        ]), $this->sortedResults($this->results($outcome)));
        self::assertSame([$nobodys->id()], $this->em->getConnection()->fetchFirstColumn('SELECT id FROM received_document'));
    }

    public function testErasureDeletesTheDraftsNamedAsThePersonWhateverTheCaseOfTheirLetters(): void
    {
        $upper = $this->document(null, 'ŠÁRKA WOLFOVÁ', $this->otherUser);
        $lower = $this->document(null, 'šárka wolfová', $this->otherUser);
        $this->em->flush();
        $this->em->clear();

        $outcome = $this->source->erase(new DataSubject([Id::generate()], [], [], ['Šárka Wolfová']), new FoundRecords(
            new FoundRecord('received_document', $upper->id(), FoundBy::Mention),
            new FoundRecord('received_document', $lower->id(), FoundBy::Mention),
        ), new ErasureContext(Id::generate(), $this->clock->now()));

        self::assertSame([['received_document', $upper->id(), 'deleted'], ['received_document', $lower->id(), 'deleted']], $this->results($outcome));
    }

    public function testErasureOfALineOrAReadingFoundWithoutItsDocumentFollowsTheDocument(): void
    {
        $lined = $this->document($this->company, 'Supplier Example s.r.o.', $this->otherUser, ['Training of Jana Nováková']);
        $read = $this->document($this->company, 'Supplier Example s.r.o.', $this->otherUser);
        $reading = new DocumentReading($read, 1, $this->clock->now());
        $reading->finish(new Reading([new ReadValue(ReadField::SupplierName, 'Jana Nováková', 'text')]), [], [], [], $this->clock->now());
        $this->em->persist($reading);
        $this->em->flush();
        $gone = Id::generate();
        $this->em->clear();

        [$outcome] = $this->erase(new FoundRecords(
            new FoundRecord('received_document_line', $lined->lines()[0]->id(), FoundBy::Mention),
            new FoundRecord('received_document_line', $gone, FoundBy::Mention),
            new FoundRecord('received_document_reading', $read->id(), FoundBy::Mention),
        ));

        self::assertSame([
            ['received_document_line', $lined->lines()[0]->id(), 'erased'],
            ['received_document_line', $gone, 'deleted'],
            ['received_document_reading', $read->id(), 'erased'],
        ], $this->results($outcome));
        $connection = $this->em->getConnection();
        self::assertSame('Training of [erased]', $connection->fetchOne('SELECT text FROM received_document_line WHERE document_id = ?', [$lined->id()]));
        $values = $connection->fetchOne('SELECT read_values FROM received_document_reading WHERE document_id = ?', [$read->id()]);
        self::assertIsString($values);
        self::assertStringNotContainsStringIgnoringCase('Nov', $values);
    }

    public function testErasureErasesThePersonalValuesOfAMailThePersonSentAndOnlyTheMentionsInAnother(): void
    {
        $sent = $this->intake($this->otherUser, 'jana.novakova@example.com');
        $owned = $this->intake($this->janaUser, 'office@example.com');
        $this->em->flush();
        $personal = new class implements PersonalValues {
            /** @var list<array{string, string}> */
            public array $calls = [];

            public function erase(object $entity, DataSubject $subject, array $keep = []): array
            {
                $this->calls[] = ['erase', $entity::class];

                return [];
            }

            public function eraseMentions(object $entity, DataSubject $subject): bool
            {
                $this->calls[] = ['eraseMentions', $entity::class];

                return false;
            }
        };
        $container = self::getContainer();
        $source = new ReceivedDocumentsPersonalData($this->em, $container->get(RecordValues::class), $container->get(Attachments::class), $container->get(AttachmentFiles::class), $personal, $container->get(Retention::class));

        $source->erase($this->jana(), new FoundRecords(
            new FoundRecord('received_document_mail_intake', $sent->id(), FoundBy::EmailAddress),
            new FoundRecord('received_document_mail_intake', $owned->id(), FoundBy::User),
        ), new ErasureContext(Id::generate(), $this->clock->now()));

        self::assertSame([['erase', MailIntake::class], ['eraseMentions', MailIntake::class]], $personal->calls);
    }

    public function testErasureRefusesARecordReceivedDocumentsDoNotKeep(): void
    {
        $this->expectException(\LogicException::class);
        $this->expectExceptionMessageIsOrContains('Received documents keep no record "invoice".');

        $this->source->erase($this->jana(), new FoundRecords(new FoundRecord('invoice', Id::generate(), FoundBy::Contact)), new ErasureContext(Id::generate(), $this->clock->now()));
    }

    public function testErasureOfAFoundDraftThatIsGoneGivesItDeleted(): void
    {
        $gone = Id::generate();

        $outcome = $this->source->erase($this->jana(), new FoundRecords(new FoundRecord('received_document', $gone, FoundBy::Contact), new FoundRecord('received_document_mail_intake', $gone, FoundBy::EmailAddress)), new ErasureContext(Id::generate(), $this->clock->now()));

        self::assertSame([['received_document', $gone, 'deleted'], ['received_document_mail_intake', $gone, 'deleted']], $this->results($outcome));
    }

    public function testErasureReplacesOnlyTheMentionsInTheDraftsOfOthers(): void
    {
        $created = $this->document($this->company, 'Supplier Example s.r.o.', $this->janaUser, ['Training of Jana Nováková', 'Room']);
        $file = $this->attach($created, 'Training.pdf');
        $trashed = $this->document($this->company, 'Supplier Example s.r.o.', $this->otherUser);
        $trashed->trash($this->clock->now(), $this->otherUser, 'Sent again by jana.novakova@example.com');
        $read = $this->document($this->company, 'Jana Nováková s.r.o.', $this->otherUser);
        $reading = new DocumentReading($read, 1, $this->clock->now());
        $reading->finish(new Reading([new ReadValue(ReadField::SupplierName, 'Jana Nováková s.r.o.', 'text')]), [], [], [], $this->clock->now());
        $this->em->persist($reading);
        $this->em->flush();
        $found = $this->source->find($this->jana(parties: [Id::generate()]));
        $this->em->clear();

        [$outcome, $context] = $this->erase($found);

        self::assertSame($this->sortedResults([
            ['received_document', $created->id(), 'erased'],
            ['received_document_line', $created->lines()[0]->id(), 'erased'],
            ['received_document_line', $created->lines()[1]->id(), 'erased'],
            ['received_document', $trashed->id(), 'erased'],
            ['received_document', $read->id(), 'erased'],
            ['received_document_reading', $read->id(), 'erased'],
        ]), $this->sortedResults($this->results($outcome)));
        $connection = $this->em->getConnection();
        self::assertSame(['Training of [erased]', 'Room'], $connection->fetchFirstColumn('SELECT text FROM received_document_line WHERE document_id = ? ORDER BY position', [$created->id()]));
        self::assertSame($this->janaUser, $connection->fetchOne('SELECT created_by FROM received_document WHERE id = ?', [$created->id()]));
        self::assertSame('Sent again by [erased]', $connection->fetchOne('SELECT deleted_reason FROM received_document WHERE id = ?', [$trashed->id()]));
        self::assertSame('Jana Nováková s.r.o.', $connection->fetchOne('SELECT supplier_name FROM received_document WHERE id = ?', [$read->id()]), 'A company keeps its name.');
        $values = $connection->fetchOne('SELECT read_values FROM received_document_reading WHERE document_id = ?', [$read->id()]);
        self::assertIsString($values);
        self::assertStringContainsString('[erased] s.r.o.', $values);
        self::assertStringNotContainsStringIgnoringCase('Nov', $values);
        self::assertSame([], $context->workAfterwards());
        self::assertFileExists($file['path']);
    }

    public function testErasureErasesTheMailsThePersonSentAndTheMentionsInOthers(): void
    {
        $owned = $this->intake($this->janaUser, 'office@example.com', [['name' => 'Notes of Jana Nováková.pdf', 'reason' => 'not_a_document']]);
        $sent = $this->intake($this->otherUser, 'Jana.Novakova@Example.com', [['name' => 'Jana Nováková CV.pdf', 'reason' => 'not_a_document']]);
        $skipped = $this->intake($this->otherUser, 'office@example.com', [['name' => 'For jana.novakova@example.com.pdf', 'reason' => 'too_large']]);
        $this->em->flush();
        $found = $this->source->find($this->jana(parties: []));
        $this->em->clear();

        [$outcome] = $this->erase($found);

        self::assertSame($this->sortedResults([
            ['received_document_mail_intake', $owned->id(), 'erased'],
            ['received_document_mail_intake', $sent->id(), 'erased'],
            ['received_document_mail_intake', $skipped->id(), 'erased'],
        ]), $this->sortedResults($this->results($outcome)));
        $connection = $this->em->getConnection();
        self::assertSame($this->janaUser, $connection->fetchOne('SELECT owner_user_id FROM received_document_mail_intake WHERE id = ?', [$owned->id()]));
        foreach ([$owned->id() => 'Notes of [erased].pdf', $sent->id() => '[erased] CV.pdf', $skipped->id() => 'For [erased].pdf'] as $id => $name) {
            $skippedJson = $connection->fetchOne('SELECT skipped FROM received_document_mail_intake WHERE id = ?', [$id]);
            self::assertIsString($skippedJson);
            $list = json_decode($skippedJson, true, flags: \JSON_THROW_ON_ERROR);
            self::assertIsArray($list);
            self::assertIsArray($list[0]);
            self::assertSame($name, $list[0]['name'] ?? null);
        }
    }

    /**
     * Erases as the Privacy module does: in a transaction, one flush at the end.
     *
     * @return array{ErasureOutcome, ErasureContext}
     */
    private function erase(FoundRecords $found): array
    {
        $context = new ErasureContext(Id::generate(), $this->clock->now());
        $outcome = $this->em->wrapInTransaction(function () use ($found, $context): ErasureOutcome {
            $outcome = $this->source->erase($this->jana(), $found, $context);
            $this->em->flush();

            return $outcome;
        });
        $this->em->clear();
        self::assertCount(\count($found), $outcome->records, 'Every found record has an outcome.');

        return [$outcome, $context];
    }

    /**
     * @return list<array{string, string, string}>
     */
    private function results(ErasureOutcome $outcome): array
    {
        return array_map(static fn (RecordErasure $record): array => [$record->record, $record->id, $record->result->value], $outcome->records);
    }

    /**
     * @param list<array{string, string, string}> $results
     *
     * @return list<array{string, string, string}>
     */
    private function sortedResults(array $results): array
    {
        sort($results);

        return $results;
    }

    /**
     * Records the document as recording leaves it, without the checks of a complete one.
     */
    private function record(ReceivedDocument $document): void
    {
        $this->em->getConnection()->executeStatement("UPDATE received_document SET state = 'recorded', evidence_number = ?, recorded_by = ?, recorded_at = created_at WHERE id = ?", ['PD-'.$document->id(), $this->otherUser, $document->id()]);
        $this->em->clear();
    }

    /**
     * @return array<string, list<array<string, mixed>>>
     */
    private function rows(): array
    {
        $rows = [];
        foreach (['received_document', 'received_document_line', 'received_document_reading', 'received_document_payment', 'attachment'] as $table) {
            $rows[$table] = $this->em->getConnection()->fetchAllAssociative('SELECT * FROM '.$table.' ORDER BY 1');
        }

        return $rows;
    }

    /**
     * @param list<string>|null $parties
     * @param list<string>|null $users
     */
    private function jana(?array $parties = null, ?array $users = null): DataSubject
    {
        return new DataSubject($parties ?? [$this->jana->id()], $users ?? [$this->janaUser], ['jana.novakova@example.com'], ['Jana Nováková']);
    }

    /**
     * A draft of 100 CZK and 21 % VAT, split into the lines given.
     *
     * @param list<string> $lines
     */
    private function document(?Party $supplier, string $supplierName, ?string $createdBy, array $lines = []): ReceivedDocument
    {
        $czk = Currency::of('CZK');
        $address = new Address('Example Street 1', 'Example City', '100 00', 'CZ');
        $inputs = [];
        foreach ($lines as $index => $text) {
            $inputs[] = new ReceivedDocumentLineInput($text, Money::ofMinor(0 === $index ? 10_000 - 100 * (\count($lines) - 1) : 100, $czk), '21');
        }
        $document = new ReceivedDocument(new ReceivedDocumentContent(
            ReceivedDocumentKind::TaxInvoice,
            PurchaseTaxTreatment::Domestic,
            $supplier,
            new SupplierSnapshot($supplierName, null, null, $address),
            'FV-1',
            '2026001',
            new \DateTimeImmutable('2026-12-01'),
            new \DateTimeImmutable('2026-12-01'),
            new \DateTimeImmutable('2026-12-15'),
            new \DateTimeImmutable('2026-12-02'),
            $czk,
            Money::ofMinor(12_100, $czk),
            null,
            null,
            [new VatRecapLine(VatRate::of('21'), Money::ofMinor(10_000, $czk), Money::ofMinor(2_100, $czk))],
            null,
            null,
            [] === $inputs ? null : $inputs,
        ), $createdBy, $this->clock->now());
        $this->em->persist($document);

        return $document;
    }

    /**
     * @param list<array{name: string, reason: string}> $skipped
     */
    private function intake(string $owner, string $from, array $skipped = []): MailIntake
    {
        $id = Id::generate();
        $this->em->persist(new MailMessage($id, $this->address, InboundChannel::Imap, hash('sha256', $id), 'raw/'.$id, self::HASH, 10, null, null, [], $from, 'Invoices', null, $this->clock->now(), 'verified', null));
        $intake = new MailIntake($id, $owner, $this->address->id(), 'verified', $this->clock->now());
        $intake->finish(0, $skipped, $this->clock->now());
        $this->em->persist($intake);

        return $intake;
    }

    /**
     * Stores a file as the original of the document and returns its attachment id and its path in the store.
     *
     * @return array{id: string, path: string}
     */
    private function attach(ReceivedDocument $document, string $name): array
    {
        $content = "%PDF-1.4\n".$name."\n%%EOF";
        $source = tempnam(sys_get_temp_dir(), 'privacy');
        self::assertIsString($source);
        file_put_contents($source, $content);
        $this->paths[] = $source;
        $id = Id::generate();
        $files = self::getContainer()->get(AttachmentFiles::class);
        $key = $files->store($id, $source);
        $path = $files->locate($id, $key);
        $this->paths[] = $path;
        $this->em->persist(new Attachment($id, ReceivedDocument::ATTACHMENT_KIND, $document->id(), $name, 'application/pdf', \strlen($content), hash('sha256', $content), $key, $this->otherUser, $this->clock->now()));
        $document->attachOriginal($id);

        return ['id' => $id, 'path' => $path];
    }

    /**
     * @param list<FoundRecord> $records
     *
     * @return list<FoundRecord>
     */
    private function sorted(array $records): array
    {
        usort($records, static fn (FoundRecord $a, FoundRecord $b): int => [$a->record, $a->id] <=> [$b->record, $b->id]);

        return $records;
    }
}
