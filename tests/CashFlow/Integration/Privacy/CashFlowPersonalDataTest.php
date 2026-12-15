<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Tests\CashFlow\Integration\Privacy;

use Foresi\CashFlow\Contract\FlowCategory;
use Foresi\CashFlow\Contract\FlowDirection;
use Foresi\CashFlow\Domain\DocumentPairing;
use Foresi\CashFlow\Domain\MatchRule;
use Foresi\CashFlow\Domain\PlannedItem;
use Foresi\CashFlow\Domain\PlannedItemTerms;
use Foresi\CashFlow\Integration\Privacy\CashFlowPersonalData;
use Foresi\Party\Domain\Party;
use Foresi\Party\Domain\PartyKind;
use Foresi\Privacy\Contract\RecordValues;
use Foresi\Shared\Contract\Privacy\DataSubject;
use Foresi\Shared\Contract\Privacy\ErasureContext;
use Foresi\Shared\Contract\Privacy\FoundBy;
use Foresi\Shared\Contract\Privacy\FoundRecord;
use Foresi\Shared\Contract\Privacy\FoundRecords;
use Foresi\Shared\Domain\Currency;
use Foresi\Shared\Domain\Id;
use Foresi\Shared\Domain\Money;
use Foresi\Tests\CashFlow\Support\CashFlowTestCase;
use Foresi\Tests\Support\Privacy\InMemoryPersonalDataExport;

/**
 * Jana Nováková is a contact the firm plans payments with, and a user who
 * decides pairings. Her planned items and pairings are found, each for its
 * reason, and those of the firm's customer are not.
 */
final class CashFlowPersonalDataTest extends CashFlowTestCase
{
    private CashFlowPersonalData $source;
    private Party $jana;
    private string $janaUser;

    protected function setUp(): void
    {
        parent::setUp();
        // Built here, as nothing asks the sources before the Privacy module does.
        $this->source = new CashFlowPersonalData($this->em, self::getContainer()->get(RecordValues::class));
        $this->jana = new Party(PartyKind::Person, 'Jana Nováková', null, null, '');
        $this->em->persist($this->jana);
        $this->janaUser = Id::generate();
        $this->em->flush();
    }

    public function testFindsThePlannedItemsOfTheContactAndThoseNamingThePerson(): void
    {
        $theirs = $this->item('Rent', $this->jana);
        $also = $this->item('Lease', $this->jana);
        $named = $this->item('Salary of JANA Nováková', $this->customer);
        $this->item('Cloud host', $this->customer);
        $this->item('Jan Novák', null);
        $this->em->flush();

        $found = $this->source->find($this->subject());

        self::assertEquals([
            new FoundRecord('cash_flow_planned_item', $theirs->id(), FoundBy::Contact),
            new FoundRecord('cash_flow_planned_item', $also->id(), FoundBy::Contact),
            new FoundRecord('cash_flow_planned_item', $named->id(), FoundBy::Mention),
        ], $found->all());
    }

    public function testFindsThePairingsOfTheContactAndThoseTheUserDecided(): void
    {
        $item = $this->item('Cloud host', $this->customer);
        $theirs = $this->pairing($this->jana, $item);
        $decided = $this->pairing($this->customer, $item);
        $decided->decline($this->janaUser, $this->clock->now());
        $other = $this->pairing($this->customer, $item);
        $other->decline($this->owner->user()->id(), $this->clock->now());
        $this->em->flush();

        $found = $this->source->find(new DataSubject([$this->jana->id()], [$this->janaUser, 'not a uuid']));

        self::assertEquals([
            new FoundRecord('cash_flow_document_pairing', $theirs->id(), FoundBy::Contact),
            new FoundRecord('cash_flow_document_pairing', $decided->id(), FoundBy::User),
        ], $found->all());
    }

    public function testFindsNothingOfOthers(): void
    {
        $item = $this->item('Salary of Jana Nováková', $this->customer);
        $this->pairing($this->customer, $item);
        $this->em->flush();

        self::assertTrue($this->source->find(new DataSubject([Id::generate()], [$this->janaUser]))->isEmpty());
    }

    public function testExportsTheFoundRecords(): void
    {
        $item = $this->item('Rent', $this->jana);
        $also = $this->item('Lease', $this->jana);
        $pairing = $this->pairing($this->jana, $item);
        $this->item('Cloud host', $this->customer);
        $this->em->flush();
        $this->em->clear();
        $subject = $this->subject();
        $export = new InMemoryPersonalDataExport();

        $this->source->export($subject, $this->source->find($subject), $export);

        self::assertSame(['cash_flow_planned_item', 'cash_flow_document_pairing'], array_keys($export->records));
        self::assertEqualsCanonicalizing([$item->id(), $also->id()], array_keys($export->records['cash_flow_planned_item']));
        self::assertSame('Rent', $export->valuesOf('cash_flow_planned_item', $item->id())['name'] ?? null);
        self::assertSame($this->jana->id(), $export->valuesOf('cash_flow_planned_item', $item->id())['counterparty_id'] ?? null);
        self::assertSame($this->jana->id(), $export->valuesOf('cash_flow_document_pairing', $pairing->id())['counterparty_id'] ?? null);
        self::assertSame([], $export->files);
    }

    public function testErasureComesLater(): void
    {
        $this->expectException(\LogicException::class);
        $this->expectExceptionMessageIsOrContains('Erasure of personal data comes in a later release.');

        $this->source->erase($this->subject(), new FoundRecords(), new ErasureContext(Id::generate(), $this->clock->now()));
    }

    private function subject(): DataSubject
    {
        return new DataSubject([$this->jana->id()], [$this->janaUser], ['jana.novakova@example.com'], ['Jana Nováková']);
    }

    private function item(string $name, ?Party $counterparty): PlannedItem
    {
        $item = new PlannedItem(FlowDirection::Out, new PlannedItemTerms(
            $name,
            FlowCategory::Rent,
            Money::of('100.00', Currency::of('CZK')),
            new \DateTimeImmutable('2026-11-20'),
            null,
            $counterparty,
            true,
            MatchRule::none(),
        ), $this->clock->now());
        $this->em->persist($item);

        return $item;
    }

    private function pairing(Party $counterparty, PlannedItem $item): DocumentPairing
    {
        $pairing = DocumentPairing::auto('received_document', Id::generate(), $counterparty, $item, new \DateTimeImmutable('2026-11-20'), $this->clock->now());
        $this->em->persist($pairing);

        return $pairing;
    }
}
