<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Tests\Deals\Integration\Privacy;

use Foresi\Deals\Contract\Field\DealExtension;
use Foresi\Deals\Domain\BillingPlanEntry;
use Foresi\Deals\Domain\Deal;
use Foresi\Deals\Integration\Privacy\DealsPersonalData;
use Foresi\Identity\Domain\Membership;
use Foresi\Identity\Domain\Role;
use Foresi\Party\Domain\Party;
use Foresi\Party\Domain\PartyKind;
use Foresi\Privacy\Contract\RecordValues;
use Foresi\Shared\Contract\Field\Fields;
use Foresi\Shared\Contract\Privacy\DataSubject;
use Foresi\Shared\Contract\Privacy\ErasureContext;
use Foresi\Shared\Contract\Privacy\FoundBy;
use Foresi\Shared\Contract\Privacy\FoundRecord;
use Foresi\Shared\Contract\Privacy\FoundRecords;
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

    public function testErasureComesLater(): void
    {
        $this->expectException(\LogicException::class);
        $this->expectExceptionMessageIsOrContains('Erasure of personal data comes in a later release.');

        $this->source()->erase($this->subject(), new FoundRecords(), new ErasureContext(Id::generate(), $this->clock->now()));
    }

    private function source(): DealsPersonalData
    {
        $container = self::getContainer();

        return new DealsPersonalData($this->em, $container->get(RecordValues::class), $this->fields);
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
