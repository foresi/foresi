<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Tests\Party\Integration\Privacy;

use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use Foresi\Country\Domain\ContactPeppolAddress;
use Foresi\Party\Contract\Field\ContactExtension;
use Foresi\Party\Domain\Address;
use Foresi\Party\Domain\AddressType;
use Foresi\Party\Domain\ContactLink;
use Foresi\Party\Domain\EmailPurpose;
use Foresi\Party\Domain\Iban;
use Foresi\Party\Domain\Party;
use Foresi\Party\Domain\PartyAddress;
use Foresi\Party\Domain\PartyBankAccount;
use Foresi\Party\Domain\PartyEmail;
use Foresi\Party\Domain\PartyKind;
use Foresi\Party\Domain\RegistrationNumber;
use Foresi\Party\Integration\Privacy\PartyPersonalData;
use Foresi\Privacy\Contract\PersonalValues;
use Foresi\Privacy\Contract\RecordValues;
use Foresi\Shared\Contract\Field\Fields;
use Foresi\Shared\Contract\Privacy\DataSubject;
use Foresi\Shared\Contract\Privacy\ErasureContext;
use Foresi\Shared\Contract\Privacy\FoundBy;
use Foresi\Shared\Contract\Privacy\FoundRecord;
use Foresi\Shared\Contract\Privacy\FoundRecords;
use Foresi\Tests\Support\Privacy\InMemoryPersonalDataExport;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Clock\Clock;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Clock\NativeClock;

final class PartyPersonalDataTest extends KernelTestCase
{
    private EntityManagerInterface $em;
    private MockClock $clock;
    private Party $jana;
    private Party $company;
    private Party $other;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->em = self::getContainer()->get('doctrine.orm.entity_manager');
        $tool = new SchemaTool($this->em);
        $metadata = $this->em->getMetadataFactory()->getAllMetadata();
        $tool->dropSchema($metadata);
        $tool->createSchema($metadata);
        $this->clock = new MockClock('2026-12-14 09:00:00', 'UTC');
        Clock::set($this->clock);

        $this->jana = new Party(PartyKind::Person, 'Jana Example', null, null, '+420 601 000 001');
        $this->company = new Party(PartyKind::Company, 'Example Company', new RegistrationNumber('CZ', '12345695'), null, '');
        $this->other = new Party(PartyKind::Person, 'Pat Other', null, null, '');
        $this->em->persist($this->jana);
        $this->em->persist($this->company);
        $this->em->persist($this->other);
        $this->em->flush();
    }

    protected function tearDown(): void
    {
        Clock::set(new NativeClock());
        parent::tearDown();
    }

    public function testFindsTheContactAndWhatHangsOnIt(): void
    {
        $address = $this->persisted(new PartyAddress($this->jana, AddressType::Billing, new Address('Example Street 1', 'Example City', '100 00', 'CZ')));
        $email = $this->persisted(new PartyEmail($this->jana, 'jana@example.com', EmailPurpose::General));
        $account = $this->persisted(new PartyBankAccount($this->jana, Iban::fromString('CZ6508000000192000145399')));
        $link = $this->persisted(new ContactLink($this->company, $this->jana, 'Buyer'));
        $this->persisted(new PartyAddress($this->company, AddressType::Billing, new Address('Company Street 2', 'Example City', '100 00', 'CZ')));
        $this->persisted(new PartyEmail($this->company, 'office@example.com', EmailPurpose::General));
        $this->persisted(new ContactLink($this->company, $this->other, 'Owner'));
        $this->em->flush();

        self::assertSame([
            'contact '.$this->jana->id().' contact',
            'contact_address '.$address->id().' contact',
            'contact_email '.$email->id().' contact',
            'contact_bank_account '.$account->id().' contact',
            'contact_person_link '.$link->id().' contact',
        ], $this->found(new DataSubject([$this->jana->id()], [])));
    }

    public function testFindsTheLinkOfASoleTraderToItsContactPerson(): void
    {
        $trader = $this->persisted(new Party(PartyKind::SoleTrader, 'Jana Example Trading', new RegistrationNumber('CZ', '27074358'), null, ''));
        $link = $this->persisted(new ContactLink($trader, $this->other, 'Assistant'));
        $this->em->flush();

        self::assertSame([
            'contact '.$trader->id().' contact',
            'contact_person_link '.$link->id().' contact',
        ], $this->found(new DataSubject([$trader->id()], [])));
    }

    public function testFindsTheCustomFieldsOfTheContactWithAValue(): void
    {
        if (!class_exists(ContactPeppolAddress::class)) {
            self::markTestSkipped('The custom fields of contacts come from the country module.');
        }
        $fields = self::getContainer()->get(Fields::class);
        $fields->write(ContactExtension::RECORD, $this->jana->id(), [ContactPeppolAddress::ID => '1548079098355']);
        $fields->write(ContactExtension::RECORD, $this->other->id(), [ContactPeppolAddress::ID => '9999999999999']);
        $this->em->flush();

        self::assertSame([
            'contact '.$this->jana->id().' contact',
            'contact '.$this->company->id().' contact',
            'contact_custom_fields '.$this->jana->id().' contact',
        ], $this->found(new DataSubject([$this->jana->id(), $this->company->id()], [])));
    }

    public function testFindsAnotherContactsEmailAddressThatIsThePersons(): void
    {
        $email = $this->persisted(new PartyEmail($this->company, 'Jana@Example.com', EmailPurpose::Invoices));
        $this->persisted(new PartyEmail($this->company, 'office@example.com', EmailPurpose::General));
        $this->em->flush();

        self::assertSame(
            ['contact_email '.$email->id().' email_address'],
            $this->found(new DataSubject([], ['01900000-0000-7000-8000-000000000001'], ['JANA@example.com'])),
        );
    }

    public function testFindsTheContactsWhosePrivateNoteMentionsThePerson(): void
    {
        $this->company->changePrivateNote('Ask JANA EXAMPLE about the order.');
        $this->other->changePrivateNote('Sends copies to jana@example.com.');
        $unrelated = $this->persisted(new Party(PartyKind::Person, 'Lee Unrelated', null, null, ''));
        $unrelated->changePrivateNote('Jana from the warehouse, 100% sure.');
        $this->jana->changePrivateNote('Jana Example prefers mornings.');
        $this->em->flush();

        self::assertSame([
            'contact '.$this->jana->id().' contact',
            'contact '.$this->company->id().' mention',
            'contact '.$this->other->id().' mention',
        ], $this->found(new DataSubject([$this->jana->id()], [], ['jana@example.com'], ['Jana Example'])));
    }

    public function testFindsNothingOfAUserWithoutAContactAddressOrName(): void
    {
        $this->other->changePrivateNote('Nothing about anyone.');
        $this->em->flush();

        self::assertSame([], $this->found(new DataSubject([], ['01900000-0000-7000-8000-000000000001'])));
    }

    public function testExportsTheValuesOfTheFoundRecords(): void
    {
        $address = $this->persisted(new PartyAddress($this->jana, AddressType::Delivery, new Address('Example Street 1', 'Example City', '100 00', 'CZ'), 'Home'));
        $email = $this->persisted(new PartyEmail($this->jana, 'jana@example.com', EmailPurpose::General));
        $account = $this->persisted(new PartyBankAccount($this->jana, Iban::fromString('CZ6508000000192000145399'), null, 'Salary'));
        $link = $this->persisted(new ContactLink($this->company, $this->jana, 'Buyer'));
        $this->jana->changePrivateNote('Prefers mornings.');
        $withFields = class_exists(ContactPeppolAddress::class);
        if ($withFields) {
            self::getContainer()->get(Fields::class)->write(ContactExtension::RECORD, $this->jana->id(), [ContactPeppolAddress::SCHEME => '0088', ContactPeppolAddress::ID => '1548079098355']);
        }
        $this->em->flush();
        $this->em->clear();
        $subject = new DataSubject([$this->jana->id()], []);
        $source = $this->source();
        $export = new InMemoryPersonalDataExport();

        $source->export($subject, $source->find($subject), $export);

        self::assertSame(['contact', 'contact_address', 'contact_email', 'contact_bank_account', 'contact_person_link', ...($withFields ? ['contact_custom_fields'] : [])], array_keys($export->records));
        $contact = $export->valuesOf('contact', $this->jana->id());
        self::assertNotNull($contact);
        self::assertSame('Jana Example', $contact['display_name']);
        self::assertSame('+420 601 000 001', $contact['phone']);
        self::assertSame('Prefers mornings.', $contact['private_note']);
        self::assertSame('person', $contact['kind']);
        self::assertSame(['street' => 'Example Street 1', 'city' => 'Example City', 'postal_code' => '100 00', 'country_code' => 'CZ'], $export->valuesOf('contact_address', $address->id())['address'] ?? null);
        self::assertSame($this->jana->id(), $export->valuesOf('contact_address', $address->id())['party_id'] ?? null);
        self::assertSame('jana@example.com', $export->valuesOf('contact_email', $email->id())['address'] ?? null);
        self::assertSame('CZ6508000000192000145399', $export->valuesOf('contact_bank_account', $account->id())['iban'] ?? null);
        self::assertSame('Buyer', $export->valuesOf('contact_person_link', $link->id())['position'] ?? null);
        self::assertSame($this->company->id(), $export->valuesOf('contact_person_link', $link->id())['company_id'] ?? null);
        if ($withFields) {
            self::assertSame([ContactPeppolAddress::SCHEME => '0088', ContactPeppolAddress::ID => '1548079098355'], $export->valuesOf('contact_custom_fields', $this->jana->id()));
        }
        self::assertCount(1, $export->records['contact']);
        self::assertSame([], $export->files);
    }

    public function testExportsOnlyTheRecordsItIsGiven(): void
    {
        $email = $this->persisted(new PartyEmail($this->company, 'jana@example.com', EmailPurpose::General));
        $this->em->flush();
        $export = new InMemoryPersonalDataExport();

        $this->source()->export(new DataSubject([], ['01900000-0000-7000-8000-000000000001']), new FoundRecords(new FoundRecord('contact_email', $email->id(), FoundBy::EmailAddress)), $export);

        self::assertSame(['contact_email' => [$email->id()]], array_map(array_keys(...), $export->records));
    }

    public function testExportsNothingForNothingFound(): void
    {
        $export = new InMemoryPersonalDataExport();

        $this->source()->export(new DataSubject([$this->jana->id()], []), new FoundRecords(), $export);

        self::assertSame([], $export->records);
    }

    public function testErasesTheContactThatIsThePersonDeletesItsPartsAndArchivesIt(): void
    {
        $this->jana->changeMobile('+420 602 000 002');
        $this->jana->changeWebsite('https://jana.example.com');
        $this->jana->changePrivateNote('Prefers mornings.');
        $address = $this->persisted(new PartyAddress($this->jana, AddressType::Billing, new Address('Example Street 1', 'Example City', '100 00', 'CZ')));
        $email = $this->persisted(new PartyEmail($this->jana, 'jana@example.com', EmailPurpose::General));
        $account = $this->persisted(new PartyBankAccount($this->jana, Iban::fromString('CZ6508000000192000145399')));
        $link = $this->persisted(new ContactLink($this->company, $this->jana, 'Buyer'));
        $kept = $this->persisted(new PartyEmail($this->company, 'office@example.com', EmailPurpose::General));
        $otherLink = $this->persisted(new ContactLink($this->company, $this->other, 'Owner'));
        $this->em->flush();
        $trader = $this->persisted(new Party(PartyKind::SoleTrader, 'Jana Example Trading', new RegistrationNumber('CZ', '12345679'), null, '+420 603 000 003'));
        $this->em->flush();
        $subject = new DataSubject([$this->jana->id(), $trader->id()], [], ['jana@example.com'], ['Jana Example']);
        $source = $this->source();
        $found = $source->find($subject);
        $context = new ErasureContext('01900000-0000-7000-8000-000000000002', $this->clock->now());

        $outcome = $source->erase($subject, $found, $context);
        $this->em->flush();
        $this->em->clear();

        self::assertSame([
            'contact '.$this->jana->id().' erased',
            'contact '.$trader->id().' erased',
            'contact_address '.$address->id().' deleted',
            'contact_email '.$email->id().' deleted',
            'contact_bank_account '.$account->id().' deleted',
            'contact_person_link '.$link->id().' deleted',
        ], array_map(static fn (\Foresi\Shared\Contract\Privacy\RecordErasure $one): string => $one->record.' '.$one->id.' '.$one->result->value, $outcome->records));
        $jana = $this->em->find(Party::class, $this->jana->id());
        self::assertInstanceOf(Party::class, $jana);
        self::assertSame('[erased]', $jana->displayName());
        self::assertSame('[erased]', $jana->phone());
        self::assertSame('[erased]', $jana->mobile());
        self::assertSame('[erased]', $jana->website());
        self::assertSame('', $jana->privateNote());
        self::assertTrue($jana->isArchived());
        self::assertEquals($this->clock->now(), $jana->archivedAt());
        $erasedTrader = $this->em->find(Party::class, $trader->id());
        self::assertInstanceOf(Party::class, $erasedTrader);
        self::assertSame('[erased]', $erasedTrader->displayName());
        self::assertNull($erasedTrader->registrationNumber());
        self::assertNull($erasedTrader->vatId());
        foreach ([PartyAddress::class => $address, PartyEmail::class => $email, PartyBankAccount::class => $account, ContactLink::class => $link] as $class => $part) {
            self::assertNull($this->em->find($class, $part->id()), $class);
        }
        self::assertNotNull($this->em->find(PartyEmail::class, $kept->id()));
        self::assertNotNull($this->em->find(ContactLink::class, $otherLink->id()));
        $company = $this->em->find(Party::class, $this->company->id());
        self::assertInstanceOf(Party::class, $company);
        self::assertSame('Example Company', $company->displayName());
        self::assertFalse($company->isArchived());
        // A contact holds no files.
        self::assertSame([], $context->workAfterwards());
    }

    public function testErasingTheContactDeletesItsPartsAndErasesItsCustomFieldsWhetherFoundOrNot(): void
    {
        $address = $this->persisted(new PartyAddress($this->jana, AddressType::Billing, new Address('Example Street 1', 'Example City', '100 00', 'CZ')));
        $email = $this->persisted(new PartyEmail($this->jana, 'jana@example.com', EmailPurpose::General));
        $account = $this->persisted(new PartyBankAccount($this->jana, Iban::fromString('CZ6508000000192000145399')));
        $asPerson = $this->persisted(new ContactLink($this->company, $this->jana, 'Buyer'));
        $trader = $this->persisted(new Party(PartyKind::SoleTrader, 'Jana Example Trading', new RegistrationNumber('CZ', '12345679'), null, ''));
        $asCompany = $this->persisted(new ContactLink($trader, $this->other, 'Assistant'));
        $kept = $this->persisted(new PartyAddress($this->company, AddressType::Billing, new Address('Company Street 2', 'Example City', '100 00', 'CZ')));
        $withFields = class_exists(ContactPeppolAddress::class);
        if ($withFields) {
            self::getContainer()->get(Fields::class)->write(ContactExtension::RECORD, $this->jana->id(), [ContactPeppolAddress::SCHEME => '0088', ContactPeppolAddress::ID => '1548079098355']);
        }
        $this->em->flush();
        $subject = new DataSubject([$this->jana->id(), $trader->id()], []);

        $outcome = $this->source()->erase($subject, new FoundRecords(
            new FoundRecord('contact', $this->jana->id(), FoundBy::Contact),
            new FoundRecord('contact', $trader->id(), FoundBy::Contact),
        ), new ErasureContext('01900000-0000-7000-8000-000000000002', $this->clock->now()));
        $this->em->flush();
        $this->em->clear();

        self::assertSame([
            'contact '.$this->jana->id().' erased',
            'contact '.$trader->id().' erased',
        ], array_map(static fn (\Foresi\Shared\Contract\Privacy\RecordErasure $one): string => $one->record.' '.$one->id.' '.$one->result->value, $outcome->records));
        foreach ([PartyAddress::class => $address, PartyEmail::class => $email, PartyBankAccount::class => $account, ContactLink::class => $asPerson] as $class => $part) {
            self::assertNull($this->em->find($class, $part->id()), $class);
        }
        self::assertNull($this->em->find(ContactLink::class, $asCompany->id()));
        self::assertNotNull($this->em->find(PartyAddress::class, $kept->id()));
        if ($withFields) {
            self::assertSame('[erased]', $this->em->getConnection()->fetchOne('SELECT peppol_id FROM country_contact_peppol_address WHERE id = ?', [$this->jana->id()]));
        }
    }

    public function testErasesTheCustomFieldsFoundWithoutTheirContactAndGoesOn(): void
    {
        if (!class_exists(ContactPeppolAddress::class)) {
            self::markTestSkipped('The custom fields of contacts come from the country module.');
        }
        self::getContainer()->get(Fields::class)->write(ContactExtension::RECORD, $this->jana->id(), [ContactPeppolAddress::SCHEME => '0088', ContactPeppolAddress::ID => '1548079098355']);
        $email = $this->persisted(new PartyEmail($this->jana, 'jana@example.com', EmailPurpose::General));
        $this->em->flush();

        $outcome = $this->source()->erase(new DataSubject([$this->jana->id()], []), new FoundRecords(
            new FoundRecord('contact_custom_fields', $this->jana->id(), FoundBy::Contact),
            new FoundRecord('contact_email', $email->id(), FoundBy::Contact),
        ), new ErasureContext('01900000-0000-7000-8000-000000000002', $this->clock->now()));
        $this->em->flush();
        $this->em->clear();

        self::assertSame([
            'contact_custom_fields '.$this->jana->id().' erased',
            'contact_email '.$email->id().' deleted',
        ], array_map(static fn (\Foresi\Shared\Contract\Privacy\RecordErasure $one): string => $one->record.' '.$one->id.' '.$one->result->value, $outcome->records));
        self::assertSame('[erased]', $this->em->getConnection()->fetchOne('SELECT peppol_id FROM country_contact_peppol_address WHERE id = ?', [$this->jana->id()]));
        self::assertNull($this->em->find(PartyEmail::class, $email->id()));
        self::assertSame('Jana Example', $this->em->find(Party::class, $this->jana->id())?->displayName());
    }

    public function testErasesTheCustomFieldsOfTheContact(): void
    {
        if (!class_exists(ContactPeppolAddress::class)) {
            self::markTestSkipped('The custom fields of contacts come from the country module.');
        }
        $fields = self::getContainer()->get(Fields::class);
        $fields->write(ContactExtension::RECORD, $this->jana->id(), [ContactPeppolAddress::SCHEME => '0088', ContactPeppolAddress::ID => '1548079098355']);
        $fields->write(ContactExtension::RECORD, $this->other->id(), [ContactPeppolAddress::ID => '9999999999999']);
        $this->em->flush();
        $subject = new DataSubject([$this->jana->id()], []);
        $source = $this->source();

        $outcome = $source->erase($subject, $source->find($subject), new ErasureContext('01900000-0000-7000-8000-000000000002', $this->clock->now()));
        $this->em->flush();
        $this->em->clear();

        self::assertContains('contact_custom_fields '.$this->jana->id().' erased', array_map(static fn (\Foresi\Shared\Contract\Privacy\RecordErasure $one): string => $one->record.' '.$one->id.' '.$one->result->value, $outcome->records));
        // Straight from the table: the fields keep what they read for the request.
        $stored = array_column($this->em->getConnection()->fetchAllAssociative('SELECT id, peppol_scheme, peppol_id FROM country_contact_peppol_address'), null, 'id');
        self::assertSame('[erased]', $stored[$this->jana->id()]['peppol_id'] ?? null);
        self::assertSame('0088', $stored[$this->jana->id()]['peppol_scheme'] ?? null);
        self::assertSame('9999999999999', $stored[$this->other->id()]['peppol_id'] ?? null);
    }

    public function testDeletesAnotherContactsEmailAddressThatIsThePersons(): void
    {
        $email = $this->persisted(new PartyEmail($this->company, 'Jana@Example.com', EmailPurpose::Invoices));
        $kept = $this->persisted(new PartyEmail($this->company, 'office@example.com', EmailPurpose::General));
        $this->em->flush();
        $subject = new DataSubject([], ['01900000-0000-7000-8000-000000000001'], ['jana@example.com']);
        $source = $this->source();

        $outcome = $source->erase($subject, $source->find($subject), new ErasureContext('01900000-0000-7000-8000-000000000002', $this->clock->now()));
        $this->em->flush();
        $this->em->clear();

        self::assertSame(['contact_email '.$email->id().' deleted'], array_map(static fn (\Foresi\Shared\Contract\Privacy\RecordErasure $one): string => $one->record.' '.$one->id.' '.$one->result->value, $outcome->records));
        self::assertNull($this->em->find(PartyEmail::class, $email->id()));
        self::assertNotNull($this->em->find(PartyEmail::class, $kept->id()));
        $company = $this->em->find(Party::class, $this->company->id());
        self::assertInstanceOf(Party::class, $company);
        self::assertSame('Example Company', $company->displayName());
    }

    public function testReplacesOnlyTheMentionsInTheNoteOfAnotherContact(): void
    {
        $this->company->changePrivateNote('Ask JANA EXAMPLE about the order, or write to jana@example.com.');
        $this->em->flush();
        $subject = new DataSubject([], ['01900000-0000-7000-8000-000000000001'], ['jana@example.com'], ['Jana Example']);
        $source = $this->source();

        $outcome = $source->erase($subject, $source->find($subject), new ErasureContext('01900000-0000-7000-8000-000000000002', $this->clock->now()));
        $this->em->flush();
        $this->em->clear();

        self::assertSame(['contact '.$this->company->id().' erased'], array_map(static fn (\Foresi\Shared\Contract\Privacy\RecordErasure $one): string => $one->record.' '.$one->id.' '.$one->result->value, $outcome->records));
        $company = $this->em->find(Party::class, $this->company->id());
        self::assertInstanceOf(Party::class, $company);
        self::assertSame('Ask [erased] about the order, or write to [erased].', $company->privateNote());
        self::assertSame('Example Company', $company->displayName());
        self::assertSame('12345695', $company->registrationNumber()?->value);
        self::assertFalse($company->isArchived());
    }

    public function testNeverErasesACompanyEvenWhenAskedTo(): void
    {
        $email = $this->persisted(new PartyEmail($this->company, 'office@example.com', EmailPurpose::General));
        $this->company->changePrivateNote('Jana Example signs the orders.');
        $this->em->flush();
        $subject = new DataSubject([$this->company->id()], [], [], ['Jana Example']);

        $outcome = $this->source()->erase($subject, new FoundRecords(new FoundRecord('contact', $this->company->id(), FoundBy::Contact)), new ErasureContext('01900000-0000-7000-8000-000000000002', $this->clock->now()));
        $this->em->flush();
        $this->em->clear();

        self::assertSame(['contact '.$this->company->id().' erased'], array_map(static fn (\Foresi\Shared\Contract\Privacy\RecordErasure $one): string => $one->record.' '.$one->id.' '.$one->result->value, $outcome->records));
        $company = $this->em->find(Party::class, $this->company->id());
        self::assertInstanceOf(Party::class, $company);
        self::assertSame('Example Company', $company->displayName());
        self::assertSame('[erased] signs the orders.', $company->privateNote());
        self::assertFalse($company->isArchived());
        self::assertNotNull($this->em->find(PartyEmail::class, $email->id()));
    }

    public function testARecordGoneSinceItWasFoundIsDeleted(): void
    {
        $outcome = $this->source()->erase(new DataSubject([$this->jana->id()], []), new FoundRecords(
            new FoundRecord('contact_email', '01900000-0000-7000-8000-0000000000e1', FoundBy::Contact),
        ), new ErasureContext('01900000-0000-7000-8000-000000000002', $this->clock->now()));

        self::assertSame(['contact_email 01900000-0000-7000-8000-0000000000e1 deleted'], array_map(static fn (\Foresi\Shared\Contract\Privacy\RecordErasure $one): string => $one->record.' '.$one->id.' '.$one->result->value, $outcome->records));
    }

    /**
     * @return list<string> each found record as "kind id reason"
     */
    private function found(DataSubject $subject): array
    {
        return array_map(static fn (FoundRecord $found): string => $found->record.' '.$found->id.' '.$found->by->value, $this->source()->find($subject)->all());
    }

    private function source(): PartyPersonalData
    {
        $container = self::getContainer();

        return new PartyPersonalData($this->em, $container->get(RecordValues::class), $container->get(Fields::class), $container->get(PersonalValues::class));
    }

    /**
     * @template T of object
     *
     * @param T $entity
     *
     * @return T
     */
    private function persisted(object $entity): object
    {
        $this->em->persist($entity);

        return $entity;
    }
}
