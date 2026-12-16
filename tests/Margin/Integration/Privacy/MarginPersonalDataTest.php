<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Tests\Margin\Integration\Privacy;

use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use Foresi\Margin\Domain\Allocation;
use Foresi\Margin\Domain\AllocationKind;
use Foresi\Margin\Domain\AllocationShare;
use Foresi\Margin\Domain\CostShare;
use Foresi\Margin\Domain\CostShareSource;
use Foresi\Margin\Domain\DocumentAllocation;
use Foresi\Margin\Domain\LineAllocation;
use Foresi\Margin\Domain\PlannedAllocation;
use Foresi\Margin\Domain\RebillLink;
use Foresi\Margin\Domain\RebillPairing;
use Foresi\Margin\Domain\Recipient;
use Foresi\Margin\Domain\SupplierDefault;
use Foresi\Margin\Integration\Privacy\MarginPersonalData;
use Foresi\Privacy\Contract\PersonalValues;
use Foresi\Privacy\Contract\RecordValues;
use Foresi\Shared\Contract\Privacy\DataSubject;
use Foresi\Shared\Contract\Privacy\ErasureContext;
use Foresi\Shared\Contract\Privacy\FoundBy;
use Foresi\Shared\Contract\Privacy\FoundRecord;
use Foresi\Shared\Contract\Privacy\FoundRecords;
use Foresi\Shared\Domain\Id;
use Foresi\Tests\Support\Privacy\InMemoryPersonalDataExport;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Clock\MockClock;

/**
 * The margins answer a request about a person (ADR 0058): what is assigned to
 * a client or supplier who is a person, and the assignments a user made.
 */
final class MarginPersonalDataTest extends KernelTestCase
{
    private const string PARTY = '019a0000-0000-7000-8000-00000000a001';
    private const string OTHER_PARTY = '019a0000-0000-7000-8000-00000000a002';
    private const string USER = '019a0000-0000-7000-8000-00000000b001';
    private const string OTHER_USER = '019a0000-0000-7000-8000-00000000b002';

    private EntityManagerInterface $em;
    private MarginPersonalData $source;
    private MockClock $clock;

    protected function setUp(): void
    {
        self::bootKernel();
        $container = self::getContainer();
        $this->em = $container->get(EntityManagerInterface::class);
        $tool = new SchemaTool($this->em);
        $metadata = $this->em->getMetadataFactory()->getAllMetadata();
        $tool->dropSchema($metadata);
        $tool->createSchema($metadata);
        $this->clock = new MockClock('2026-12-10 09:00:00', 'UTC');
        $this->source = new MarginPersonalData($this->em, $container->get(RecordValues::class), $container->get(PersonalValues::class));
    }

    public function testFindsWhatIsAssignedToTheContact(): void
    {
        $document = $this->documentAllocation(self::PARTY, self::OTHER_USER);
        $this->documentAllocation(self::OTHER_PARTY, self::OTHER_USER);
        $line = $this->lineAllocation(self::OTHER_PARTY, self::PARTY, self::OTHER_USER);
        $this->lineAllocation(self::OTHER_PARTY, null, self::OTHER_USER);
        $planned = $this->plannedAllocation(self::PARTY, self::OTHER_USER);
        $this->plannedAllocation(self::OTHER_PARTY, self::OTHER_USER);
        $this->plannedAllocation(null, self::OTHER_USER);
        $asSupplier = $this->supplierDefault(self::PARTY, null);
        $asRecipient = $this->supplierDefault(self::OTHER_PARTY, self::PARTY);
        $this->supplierDefault('019a0000-0000-7000-8000-00000000a003', self::OTHER_PARTY);
        $pairing = $this->pairing(self::PARTY);
        $this->pairing(self::OTHER_PARTY);
        $share = $this->costShare(self::PARTY);
        $this->costShare(self::OTHER_PARTY);
        $this->costShare(null);
        $this->em->persist(new RebillLink(Id::generate(), Id::generate(), Id::generate(), $this->clock->now()));
        $this->em->flush();

        $found = $this->source->find(new DataSubject([self::PARTY], []));

        self::assertEqualsCanonicalizing([
            new FoundRecord('margin_document_allocation', $document, FoundBy::Contact),
            new FoundRecord('margin_line_allocation', $line, FoundBy::Contact),
            new FoundRecord('margin_planned_allocation', $planned, FoundBy::Contact),
            new FoundRecord('margin_supplier_default', $asSupplier, FoundBy::Contact),
            new FoundRecord('margin_supplier_default', $asRecipient, FoundBy::Contact),
            new FoundRecord('margin_rebill_pairing', $pairing, FoundBy::Contact),
            new FoundRecord('margin_cost_share', $share, FoundBy::Contact),
        ], $found->all());
    }

    public function testFindsTheAssignmentsTheUserMade(): void
    {
        $document = $this->documentAllocation(self::OTHER_PARTY, self::USER);
        $line = $this->lineAllocation(self::OTHER_PARTY, null, self::USER);
        $planned = $this->plannedAllocation(null, self::USER);
        $this->documentAllocation(self::OTHER_PARTY, self::OTHER_USER);
        $this->lineAllocation(self::OTHER_PARTY, null, self::OTHER_USER);
        $this->plannedAllocation(null, self::OTHER_USER);
        $this->em->flush();

        $found = $this->source->find(new DataSubject([], [self::USER]));

        self::assertEqualsCanonicalizing([
            new FoundRecord('margin_document_allocation', $document, FoundBy::User),
            new FoundRecord('margin_line_allocation', $line, FoundBy::User),
            new FoundRecord('margin_planned_allocation', $planned, FoundBy::User),
        ], $found->all());
    }

    public function testTheContactComesBeforeTheUser(): void
    {
        $document = $this->documentAllocation(self::PARTY, self::USER);
        $this->em->flush();

        $found = $this->source->find(new DataSubject([self::PARTY], [self::USER], ['jana@example.com'], ['Jana Example']));

        self::assertEquals([new FoundRecord('margin_document_allocation', $document, FoundBy::Contact)], $found->all());
    }

    public function testFindsNothingOfOtherPeople(): void
    {
        $this->documentAllocation(self::OTHER_PARTY, self::OTHER_USER);
        $this->lineAllocation(self::OTHER_PARTY, null, self::OTHER_USER);
        $this->costShare(self::OTHER_PARTY);
        $this->em->flush();

        self::assertTrue($this->source->find(new DataSubject([self::PARTY], [self::USER]))->isEmpty());
    }

    public function testExportsTheFoundRecords(): void
    {
        $document = $this->documentAllocation(self::PARTY, self::USER);
        $line = $this->lineAllocation(self::OTHER_PARTY, self::PARTY, self::USER);
        $share = $this->costShare(self::PARTY);
        $this->costShare(self::PARTY);
        $this->em->flush();
        $this->em->clear();
        $export = new InMemoryPersonalDataExport();

        $this->source->export(new DataSubject([self::PARTY], []), new FoundRecords(
            new FoundRecord('margin_document_allocation', $document, FoundBy::Contact),
            new FoundRecord('margin_line_allocation', $line, FoundBy::Contact),
            new FoundRecord('margin_cost_share', $share, FoundBy::Contact),
        ), $export);

        self::assertSame(['margin_document_allocation', 'margin_line_allocation', 'margin_cost_share'], array_keys($export->records));
        self::assertSame(self::PARTY, $export->valuesOf('margin_document_allocation', $document)['recipient'] ?? null);
        self::assertSame(self::USER, $export->valuesOf('margin_document_allocation', $document)['updated_by'] ?? null);
        $allocation = $export->valuesOf('margin_line_allocation', $line)['allocation'] ?? null;
        self::assertIsArray($allocation);
        self::assertSame('percent', $allocation['kind']);
        self::assertSame(self::PARTY, $export->valuesOf('margin_cost_share', $share)['recipient'] ?? null);
        self::assertCount(1, $export->records['margin_cost_share']);
        self::assertSame([], $export->files);
    }

    public function testKeepsTheMarginsOfTheFirmPointingToTheErasedContact(): void
    {
        $document = $this->documentAllocation(self::PARTY, self::OTHER_USER);
        $line = $this->lineAllocation(self::OTHER_PARTY, self::PARTY, self::OTHER_USER);
        $planned = $this->plannedAllocation(null, self::USER);
        $asSupplier = $this->supplierDefault(self::PARTY, null);
        $pairing = $this->pairing(self::PARTY);
        $share = $this->costShare(self::PARTY);
        $this->em->flush();
        $subject = new DataSubject([self::PARTY], [self::USER], ['jana@example.com'], ['Jana Example']);
        $found = $this->source->find($subject);
        $before = new InMemoryPersonalDataExport();
        $this->source->export($subject, $found, $before);
        $context = new ErasureContext('request', $this->clock->now());

        $outcome = $this->source->erase($subject, $found, $context);
        $this->em->flush();
        $this->em->clear();

        self::assertEqualsCanonicalizing([
            'margin_document_allocation '.$document.' erased',
            'margin_line_allocation '.$line.' erased',
            'margin_planned_allocation '.$planned.' erased',
            'margin_supplier_default '.$asSupplier.' erased',
            'margin_rebill_pairing '.$pairing.' erased',
            'margin_cost_share '.$share.' erased',
        ], array_map(static fn (\Foresi\Shared\Contract\Privacy\RecordErasure $one): string => $one->record.' '.$one->id.' '.$one->result->value, $outcome->records));
        $after = new InMemoryPersonalDataExport();
        $this->source->export($subject, $this->source->find($subject), $after);
        self::assertEquals($before->records, $after->records);
        self::assertSame([], $context->workAfterwards());
    }

    public function testARecordGoneSinceItWasFoundIsDeleted(): void
    {
        $gone = Id::generate();

        $outcome = $this->source->erase(new DataSubject([self::PARTY], []), new FoundRecords(new FoundRecord('margin_cost_share', $gone, FoundBy::Contact)), new ErasureContext('request', $this->clock->now()));

        self::assertSame(['margin_cost_share '.$gone.' deleted'], array_map(static fn (\Foresi\Shared\Contract\Privacy\RecordErasure $one): string => $one->record.' '.$one->id.' '.$one->result->value, $outcome->records));
    }

    public function testAGoneRecordDoesNotStopTheErasureOfTheNext(): void
    {
        $gone = Id::generate();
        $share = $this->costShare(self::PARTY);
        $this->em->flush();

        $outcome = $this->source->erase(new DataSubject([self::PARTY], []), new FoundRecords(
            new FoundRecord('margin_cost_share', $gone, FoundBy::Contact),
            new FoundRecord('margin_cost_share', $share, FoundBy::Contact),
        ), new ErasureContext('request', $this->clock->now()));

        self::assertSame(['margin_cost_share '.$gone.' deleted', 'margin_cost_share '.$share.' erased'], array_map(static fn (\Foresi\Shared\Contract\Privacy\RecordErasure $one): string => $one->record.' '.$one->id.' '.$one->result->value, $outcome->records));
    }

    public function testErasesThePersonalValuesOfWhatIsAssignedToTheContactAndOnlyTheMentionsInTheAssignmentsTheUserMade(): void
    {
        $document = $this->documentAllocation(self::PARTY, self::OTHER_USER);
        $planned = $this->plannedAllocation(null, self::USER);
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
        $source = new MarginPersonalData($this->em, self::getContainer()->get(RecordValues::class), $personal);

        $source->erase(new DataSubject([self::PARTY], [self::USER]), new FoundRecords(
            new FoundRecord('margin_document_allocation', $document, FoundBy::Contact),
            new FoundRecord('margin_planned_allocation', $planned, FoundBy::User),
        ), new ErasureContext('request', $this->clock->now()));

        self::assertSame([['erase', DocumentAllocation::class], ['eraseMentions', PlannedAllocation::class]], $personal->calls);
    }

    private function documentAllocation(string $recipient, string $by): string
    {
        $id = Id::generate();
        $this->em->persist(new DocumentAllocation($id, Id::generate(), Recipient::client($recipient), $this->clock->now(), $by));

        return $id;
    }

    private function lineAllocation(string $first, ?string $second, string $by): string
    {
        $id = Id::generate();
        $allocation = null === $second
            ? new Allocation(AllocationKind::Whole, [new AllocationShare(Recipient::client($first))])
            : new Allocation(AllocationKind::Percent, [new AllocationShare(Recipient::client($first), '40'), new AllocationShare(Recipient::client($second), '60')]);
        $this->em->persist(new LineAllocation($id, Id::generate(), 'line-'.$id, $allocation, $this->clock->now(), $by));

        return $id;
    }

    private function plannedAllocation(?string $recipient, string $by): string
    {
        $id = Id::generate();
        $allocation = null === $recipient ? null : new Allocation(AllocationKind::Whole, [new AllocationShare(Recipient::client($recipient))]);
        $this->em->persist(new PlannedAllocation($id, Id::generate(), new \DateTimeImmutable('2026-12-01'), $allocation, $this->clock->now(), $by));

        return $id;
    }

    private function supplierDefault(string $supplier, ?string $recipient): string
    {
        $id = Id::generate();
        $this->em->persist(new SupplierDefault($id, $supplier, new \DateTimeImmutable('2026-12-01'), null === $recipient ? Recipient::own() : Recipient::client($recipient)));

        return $id;
    }

    private function pairing(string $customer): string
    {
        $id = Id::generate();
        $this->em->persist(new RebillPairing($id, Id::generate(), Id::generate(), $customer, Id::generate(), new \DateTimeImmutable('2026-12-01'), false));

        return $id;
    }

    private function costShare(?string $recipient): string
    {
        $id = Id::generate();
        $this->em->persist(new CostShare($id, Id::generate(), 'line-1', new \DateTimeImmutable('2026-12-01'), $recipient, 10_000, CostShareSource::Line));

        return $id;
    }
}
