<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Tests\Deals\Integration\Privacy;

use Foresi\Deals\Contract\Field\DealExtension;
use Foresi\Deals\Domain\BillingPlanEntry;
use Foresi\Deals\Domain\Deal;
use Foresi\Deals\Domain\DealContact;
use Foresi\Deals\Integration\Privacy\DealsPersonalData;
use Foresi\Identity\Domain\Membership;
use Foresi\Identity\Domain\Role;
use Foresi\Party\Domain\Party;
use Foresi\Party\Domain\PartyKind;
use Foresi\Privacy\Contract\PersonalValues;
use Foresi\Privacy\Contract\RecordValues;
use Foresi\Shared\Contract\Field\Fields;
use Foresi\Shared\Contract\Privacy\DataSubject;
use Foresi\Shared\Contract\Privacy\ErasureContext;
use Foresi\Shared\Contract\Privacy\ErasureOutcome;
use Foresi\Shared\Contract\Privacy\ErasureResult;
use Foresi\Shared\Contract\Privacy\FoundBy;
use Foresi\Shared\Contract\Privacy\FoundRecord;
use Foresi\Shared\Contract\Privacy\FoundRecords;
use Foresi\Shared\Contract\Privacy\RecordErasure;
use Foresi\Shared\Domain\Currency;
use Foresi\Shared\Domain\Id;
use Foresi\Shared\Domain\Money;
use Foresi\Tests\Deals\Support\SalesTestCase;
use Foresi\Tests\Shared\Fixtures\Field\LentFields;
use Foresi\Tests\Support\Privacy\InMemoryPersonalDataExport;

/**
 * The deals a person's request finds: as their client, their contact person,
 * their owner, or by a mention, with the billing plan entries and the custom
 * fields of each.
 */
final class DealsPersonalDataTest extends SalesTestCase
{
    private Party $jana;
    private Party $janaAtClient;
    private Membership $janaUser;
    private Fields $fields;

    protected function setUp(): void
    {
        parent::setUp();
        $this->jana = new Party(PartyKind::Person, 'Jana Nováková', null, null, '');
        $this->em->persist($this->jana);
        $this->janaAtClient = $this->contactPerson($this->client, 'Jana Nováková');
        $this->janaUser = $this->person('jana.novakova@example.com', 'Jana Nováková', Role::Member);
        $this->em->flush();
        $this->fields = LentFields::lend(self::getContainer(), DealExtension::RECORD);
    }

    public function testItFindsTheDealsByEachReason(): void
    {
        $asClient = $this->deal('Kitchen', $this->jana);
        $asContactPerson = $this->deal('Roof audit', contactPersonIds: [$this->janaAtClient->id(), $this->petra->id()]);
        $owned = $this->deal('Garden');
        $owned->assignTo($this->janaUser->user()->id(), $this->clock->now());
        $inTitle = $this->deal('Offer for JANA Nováková');
        $inDescription = $this->deal('Windows');
        $inDescription->describe('Windows', 'Asked by Jana Nováková herself.', $this->clock->now());
        $inLostNote = $this->deal('Doors');
        $inLostNote->lose(null, 'jana.novakova@example.com chose another firm.', $this->clock->now());
        $this->deal('Fence', contactPersonIds: [$this->petra->id()]);
        $this->em->flush();

        $found = $this->source()->find($this->subject());

        self::assertCount(6, $found);
        self::assertCount(6, $found->of(DealsPersonalData::DEAL));
        self::assertSame(FoundBy::Contact, $this->reason($found, DealsPersonalData::DEAL, $asClient->id()));
        self::assertSame(FoundBy::Contact, $this->reason($found, DealsPersonalData::DEAL, $asContactPerson->id()));
        self::assertSame(FoundBy::User, $this->reason($found, DealsPersonalData::DEAL, $owned->id()));
        self::assertSame(FoundBy::Mention, $this->reason($found, DealsPersonalData::DEAL, $inTitle->id()));
        self::assertSame(FoundBy::Mention, $this->reason($found, DealsPersonalData::DEAL, $inDescription->id()));
        self::assertSame(FoundBy::Mention, $this->reason($found, DealsPersonalData::DEAL, $inLostNote->id()));
    }

    public function testItFindsTheBillingEntriesOfTheDealsAndThoseThatMentionThePerson(): void
    {
        $hers = $this->deal('Kitchen', $this->jana);
        $owned = $this->deal('Garden');
        $owned->assignTo($this->janaUser->user()->id(), $this->clock->now());
        $other = $this->deal('Fence');
        $ofHers = $this->entry($hers, 'Deposit');
        $ofOwned = $this->entry($owned, 'Deposit');
        $mentioning = $this->entry($other, 'Second half, as agreed with Jana Nováková');
        $this->entry($other, 'First half');
        $this->em->flush();

        $found = $this->source()->find($this->subject());

        self::assertCount(3, $found->of(DealsPersonalData::BILLING_ENTRY));
        self::assertSame(FoundBy::Contact, $this->reason($found, DealsPersonalData::BILLING_ENTRY, $ofHers->id()));
        self::assertSame(FoundBy::User, $this->reason($found, DealsPersonalData::BILLING_ENTRY, $ofOwned->id()));
        self::assertSame(FoundBy::Mention, $this->reason($found, DealsPersonalData::BILLING_ENTRY, $mentioning->id()));
        self::assertNull($this->reason($found, DealsPersonalData::DEAL, $other->id()));
    }

    public function testItFindsTheCustomFieldsOfTheDealsThatHaveThem(): void
    {
        $hers = $this->deal('Kitchen', $this->jana);
        $owned = $this->deal('Garden');
        $owned->assignTo($this->janaUser->user()->id(), $this->clock->now());
        $bare = $this->deal('Bathroom', $this->jana);
        $other = $this->deal('Fence');
        $this->fields->write(DealExtension::RECORD, $hers->id(), ['test_fields_code' => 'K-17']);
        $this->fields->write(DealExtension::RECORD, $owned->id(), ['test_fields_code' => 'G-2']);
        $this->fields->write(DealExtension::RECORD, $other->id(), ['test_fields_code' => 'F-1']);
        $this->em->flush();

        $found = $this->source()->find($this->subject());

        self::assertEquals([
            new FoundRecord(DealsPersonalData::CUSTOM_FIELDS, $hers->id(), FoundBy::Contact),
            new FoundRecord(DealsPersonalData::CUSTOM_FIELDS, $owned->id(), FoundBy::User),
        ], $found->of(DealsPersonalData::CUSTOM_FIELDS));
        self::assertSame(FoundBy::Contact, $this->reason($found, DealsPersonalData::DEAL, $bare->id()));
    }

    public function testItFindsNothingOfAnotherPerson(): void
    {
        $deal = $this->deal('Kitchen', $this->jana);
        $this->entry($deal, 'Deposit');
        $this->fields->write(DealExtension::RECORD, $deal->id(), ['test_fields_code' => 'K-17']);
        $this->em->flush();

        self::assertTrue($this->source()->find(new DataSubject([Id::generate()], [Id::generate()], ['nobody@example.com'], ['Nobody Example']))->isEmpty());
        self::assertTrue($this->source()->find(new DataSubject([], [Id::generate()]))->isEmpty());
    }

    public function testItExportsTheDealsTheirEntriesAndTheirCustomFields(): void
    {
        $deal = $this->deal('Roof audit', contactPersonIds: [$this->janaAtClient->id(), $this->petra->id()]);
        $entry = $this->entry($deal, 'Deposit');
        $this->entry($this->deal('Fence'), 'Deposit');
        $this->fields->write(DealExtension::RECORD, $deal->id(), [
            'test_fields_code' => 'RA-17',
            'test_fields_due' => new \DateTimeImmutable('2026-12-01 00:00:00'),
            'test_fields_price' => Money::of('12.50', Currency::of('EUR')),
        ]);
        $this->em->flush();
        $export = new InMemoryPersonalDataExport();

        $this->source()->export($this->subject(), $this->source()->find($this->subject()), $export);

        $values = $export->valuesOf(DealsPersonalData::DEAL, $deal->id());
        self::assertNotNull($values);
        self::assertSame('Roof audit', $values['title']);
        self::assertSame($this->client->id(), $values['client_party_id']);
        self::assertSame([$this->janaAtClient->id(), $this->petra->id()], $values['contact_person_ids']);
        self::assertSame('Deposit', $export->valuesOf(DealsPersonalData::BILLING_ENTRY, $entry->id())['text'] ?? null);
        $fields = $export->valuesOf(DealsPersonalData::CUSTOM_FIELDS, $deal->id());
        self::assertNotNull($fields);
        self::assertSame('RA-17', $fields['test_fields_code']);
        self::assertSame('2026-12-01T00:00:00+00:00', $fields['test_fields_due']);
        self::assertSame(['amount_minor' => 1250, 'currency' => 'EUR'], $fields['test_fields_price']);
        self::assertCount(1, $export->records[DealsPersonalData::DEAL]);
        self::assertCount(1, $export->records[DealsPersonalData::BILLING_ENTRY]);
        self::assertCount(1, $export->records[DealsPersonalData::CUSTOM_FIELDS]);
        self::assertSame([], $export->files);
    }

    public function testADealWithoutContactPersonsExportsNone(): void
    {
        $deal = $this->deal('Kitchen', $this->jana);
        $this->em->flush();
        $export = new InMemoryPersonalDataExport();

        $this->source()->export($this->subject(), new FoundRecords(
            new FoundRecord(DealsPersonalData::DEAL, $deal->id(), FoundBy::Contact),
            new FoundRecord(DealsPersonalData::CUSTOM_FIELDS, $deal->id(), FoundBy::Contact),
        ), $export);

        self::assertSame([], $export->valuesOf(DealsPersonalData::DEAL, $deal->id())['contact_person_ids'] ?? null);
        self::assertSame([DealsPersonalData::DEAL], array_keys($export->records));
    }

    public function testErasureOfADealAboutThePersonReplacesTheMentionsAndTakesThemOffItsContactPersons(): void
    {
        $asClient = $this->deal('Kitchen for Jana Nováková', $this->jana);
        $asClient->describe('Kitchen for Jana Nováková', 'Call jana.novakova@example.com first.', $this->clock->now());
        $asContactPerson = $this->deal('Roof audit', contactPersonIds: [$this->petra->id(), $this->janaAtClient->id()]);
        $entry = $this->entry($asClient, 'Deposit from Jana Nováková');
        $this->fields->write(DealExtension::RECORD, $asClient->id(), [
            'test_fields_code' => 'K-17',
            'test_fields_long_note' => 'Jana Nováková prefers oak.',
            'test_fields_seats' => 4,
            'test_fields_contact' => $this->petra->id(),
            'test_fields_site' => 'https://example.com/kitchens',
        ]);
        $this->em->flush();

        $outcome = $this->erase();

        self::assertEqualsCanonicalizing([
            [DealsPersonalData::DEAL, $asClient->id(), ErasureResult::Erased],
            [DealsPersonalData::DEAL, $asContactPerson->id(), ErasureResult::Erased],
            [DealsPersonalData::BILLING_ENTRY, $entry->id(), ErasureResult::Erased],
            [DealsPersonalData::CUSTOM_FIELDS, $asClient->id(), ErasureResult::Erased],
        ], $this->results($outcome));
        $kitchen = $this->em->find(Deal::class, $asClient->id());
        self::assertSame('Kitchen for [erased]', $kitchen?->title());
        self::assertSame('Call [erased] first.', $kitchen->description());
        self::assertSame($this->jana->id(), $kitchen->clientPartyId());
        self::assertSame('Deposit from [erased]', $this->em->find(BillingPlanEntry::class, $entry->id())?->text());
        $people = $this->em->createQuery('SELECT c.personId FROM '.DealContact::class.' c WHERE c.dealId = :id')->setParameter('id', $asContactPerson->id())->getSingleColumnResult();
        self::assertSame([$this->petra->id()], $people);
        $fields = $this->fields->values(DealExtension::RECORD, [$asClient->id()])[$asClient->id()] ?? [];
        self::assertSame('K-17', $fields['test_fields_code'] ?? null);
        self::assertSame('[erased] prefers oak.', $fields['test_fields_long_note'] ?? null);
        self::assertSame(4, $fields['test_fields_seats'] ?? null);
        self::assertArrayNotHasKey('test_fields_contact', $fields, 'A contact field identifies, so a deal about the person loses it.');
        self::assertSame('https://example.com/kitchens', $fields['test_fields_site'] ?? null, 'A URL field its property declares no personal data keeps its value.');
    }

    public function testErasureOfADealOfTheUserOrMentioningThePersonReplacesOnlyTheMentions(): void
    {
        $owned = $this->deal('Garden', contactPersonIds: [$this->petra->id()]);
        $owned->assignTo($this->janaUser->user()->id(), $this->clock->now());
        $mentioning = $this->deal('Doors');
        $mentioning->lose(null, 'jana.novakova@example.com chose another firm.', $this->clock->now());
        $other = $this->deal('Fence');
        $entry = $this->entry($other, 'Second half, as agreed with Jana Nováková');
        $this->fields->write(DealExtension::RECORD, $owned->id(), ['test_fields_code' => 'For Jana Nováková', 'test_fields_contact' => $this->petra->id()]);
        $this->em->flush();

        $outcome = $this->erase();

        self::assertEqualsCanonicalizing([
            [DealsPersonalData::DEAL, $owned->id(), ErasureResult::Erased],
            [DealsPersonalData::DEAL, $mentioning->id(), ErasureResult::Erased],
            [DealsPersonalData::CUSTOM_FIELDS, $owned->id(), ErasureResult::Erased],
            [DealsPersonalData::BILLING_ENTRY, $entry->id(), ErasureResult::Erased],
        ], $this->results($outcome));
        self::assertSame($this->janaUser->user()->id(), $this->em->find(Deal::class, $owned->id())?->ownerUserId());
        self::assertSame('[erased] chose another firm.', $this->em->find(Deal::class, $mentioning->id())?->lostNote());
        self::assertSame('Second half, as agreed with [erased]', $this->em->find(BillingPlanEntry::class, $entry->id())?->text());
        $fields = $this->fields->values(DealExtension::RECORD, [$owned->id()])[$owned->id()] ?? [];
        self::assertSame('For [erased]', $fields['test_fields_code'] ?? null);
        self::assertSame($this->petra->id(), $fields['test_fields_contact'] ?? null);
        $people = $this->em->createQuery('SELECT c.personId FROM '.DealContact::class.' c WHERE c.dealId = :id')->setParameter('id', $owned->id())->getSingleColumnResult();
        self::assertSame([$this->petra->id()], $people);
    }

    public function testErasureOfADealGoneSinceItWasFoundSaysItIsDeleted(): void
    {
        $gone = Id::generate();
        $mentioning = $this->deal('Doors');
        $mentioning->lose(null, 'jana.novakova@example.com chose another firm.', $this->clock->now());
        $this->em->flush();
        $context = new ErasureContext(Id::generate(), $this->clock->now());

        $outcome = $this->source()->erase($this->subject(), new FoundRecords(
            new FoundRecord(DealsPersonalData::DEAL, $gone, FoundBy::Contact),
            new FoundRecord(DealsPersonalData::DEAL, $mentioning->id(), FoundBy::Mention),
        ), $context);

        self::assertEquals([RecordErasure::deleted(DealsPersonalData::DEAL, $gone), RecordErasure::erased(DealsPersonalData::DEAL, $mentioning->id())], $outcome->records);
        self::assertSame('[erased] chose another firm.', $mentioning->lostNote(), 'A record gone does not stop the erasure of the next.');
        self::assertSame([], $context->workAfterwards());
    }

    public function testErasureRefusesARecordOfAKindDealsDoesNotHave(): void
    {
        $this->expectException(\LogicException::class);
        $this->expectExceptionMessageIsOrContains('Deals has no record of the kind "invoice".');

        $this->source()->erase($this->subject(), new FoundRecords(new FoundRecord('invoice', Id::generate(), FoundBy::Contact)), new ErasureContext(Id::generate(), $this->clock->now()));
    }

    /**
     * Finds and erases Jana's deals, stores the erasure and forgets the
     * entities, so that what follows reads the database.
     */
    private function erase(): ErasureOutcome
    {
        $outcome = $this->source()->erase($this->subject(), $this->source()->find($this->subject()), new ErasureContext(Id::generate(), $this->clock->now()));
        $this->em->flush();
        $this->em->clear();

        return $outcome;
    }

    /**
     * @return list<array{string, string, ErasureResult}>
     */
    private function results(ErasureOutcome $outcome): array
    {
        return array_map(static fn (RecordErasure $record): array => [$record->record, $record->id, $record->result], $outcome->records);
    }

    private function source(): DealsPersonalData
    {
        $container = self::getContainer();

        return new DealsPersonalData($this->em, $container->get(RecordValues::class), $this->fields, $container->get(PersonalValues::class));
    }

    private function subject(): DataSubject
    {
        return new DataSubject([$this->jana->id(), $this->janaAtClient->id()], [$this->janaUser->user()->id()], ['jana.novakova@example.com'], ['Jana Nováková']);
    }

    private function entry(Deal $deal, string $text): BillingPlanEntry
    {
        $entry = BillingPlanEntry::oneOff($deal->id(), Money::of('1000.00', Currency::of('CZK')), null, $text, $this->clock->now());
        $this->em->persist($entry);

        return $entry;
    }

    private function reason(FoundRecords $found, string $record, string $id): ?FoundBy
    {
        foreach ($found->of($record) as $one) {
            if ($one->id === $id) {
                return $one->by;
            }
        }

        return null;
    }
}
