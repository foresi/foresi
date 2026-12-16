<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Tests\Idoklad\Integration\Privacy;

use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use Foresi\Idoklad\Application\IdokladFiles;
use Foresi\Idoklad\Domain\IdokladImportRun;
use Foresi\Idoklad\Domain\IdokladLink;
use Foresi\Idoklad\Domain\IdokladRecord;
use Foresi\Idoklad\Domain\IdokladResource;
use Foresi\Idoklad\Domain\ImportMode;
use Foresi\Idoklad\Domain\ImportOutcome;
use Foresi\Idoklad\Domain\ImportReport;
use Foresi\Idoklad\Integration\Privacy\IdokladPersonalData;
use Foresi\Privacy\Contract\RecordValues;
use Foresi\Shared\Contract\Privacy\DataSubject;
use Foresi\Shared\Contract\Privacy\ErasureContext;
use Foresi\Shared\Contract\Privacy\FoundBy;
use Foresi\Shared\Contract\Privacy\FoundRecord;
use Foresi\Shared\Contract\Privacy\FoundRecords;
use Foresi\Shared\Domain\Id;
use Foresi\Tests\Support\Privacy\InMemoryPersonalDataExport;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Clock\Clock;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Clock\NativeClock;

/**
 * Jana Nováková was a contact of the firm's iDoklad account, imported into
 * Foresi. The pulled records, links and import runs about her are found, each
 * for its reason, with the PDFs pulled for them, and those of others are not.
 */
final class IdokladPersonalDataTest extends KernelTestCase
{
    private EntityManagerInterface $em;
    private MockClock $clock;
    private IdokladPersonalData $source;
    private string $jana;
    private string $runId;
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
        $directory = self::getContainer()->getParameter('app.idoklad_files_dir');
        // Built here, as nothing asks the sources before the Privacy module does.
        $this->source = new IdokladPersonalData($this->em, self::getContainer()->get(RecordValues::class), $directory);
        $this->jana = Id::generate();
        $this->runId = Id::generate();
    }

    protected function tearDown(): void
    {
        foreach ($this->paths as $path) {
            @unlink($path);
        }
        Clock::set(new NativeClock());
        parent::tearDown();
    }

    public function testFindsTheRecordsAndLinksThatBecameTheContact(): void
    {
        $contact = $this->record(IdokladResource::Contacts, 11, ['CompanyName' => 'J. N.']);
        $link = $this->link(IdokladResource::Contacts, 11, $this->jana);
        $unpulled = $this->link(IdokladResource::Contacts, 12, $this->jana);
        $this->record(IdokladResource::Contacts, 13, ['CompanyName' => 'Customer Example a.s.']);
        $this->link(IdokladResource::Contacts, 13, Id::generate());
        $this->record(IdokladResource::IssuedInvoices, 11, ['Description' => 'Consulting']);
        $this->em->flush();

        $found = $this->source->find(new DataSubject([$this->jana, 'not a uuid'], []));

        self::assertEquals($this->sorted([
            new FoundRecord('idoklad_link', $link->id(), FoundBy::Contact),
            new FoundRecord('idoklad_record', $contact->id(), FoundBy::Contact),
            new FoundRecord('idoklad_link', $unpulled->id(), FoundBy::Contact),
        ]), $this->sorted($found->all()));
    }

    public function testFindsTheRecordsAndRunsThatMentionThePerson(): void
    {
        $invoice = $this->record(IdokladResource::IssuedInvoices, 21, ['PartnerName' => 'JANA Nováková', 'Description' => 'Consulting']);
        $mailed = $this->record(IdokladResource::Contacts, 22, ['Email' => 'jana.novakova@example.com']);
        $this->record(IdokladResource::IssuedInvoices, 23, ['PartnerName' => 'Customer Example a.s.']);
        $run = $this->importRun(['name' => 'Jana Nováková']);
        $this->importRun(['name' => 'Customer Example a.s.']);
        $this->em->flush();

        $found = $this->source->find($this->subject());

        self::assertEquals($this->sorted([
            new FoundRecord('idoklad_record', $invoice->id(), FoundBy::Mention),
            new FoundRecord('idoklad_record', $mailed->id(), FoundBy::Mention),
            new FoundRecord('idoklad_import_run', $run->id(), FoundBy::Mention),
        ]), $this->sorted($found->all()));
    }

    public function testAContactKeepsTheFirstReasonOfARecordFoundForBoth(): void
    {
        $contact = $this->record(IdokladResource::Contacts, 31, ['CompanyName' => 'Jana Nováková']);
        $this->link(IdokladResource::Contacts, 31, $this->jana);
        $this->em->flush();

        $found = $this->source->find($this->subject());

        self::assertEquals([new FoundRecord('idoklad_record', $contact->id(), FoundBy::Contact)], $found->of('idoklad_record'));
        self::assertCount(2, $found);
    }

    public function testFindsNothingOfOthersNorWithoutNames(): void
    {
        $this->record(IdokladResource::Contacts, 41, ['CompanyName' => 'Jana Nováková']);
        $this->link(IdokladResource::Contacts, 41, Id::generate());
        $this->importRun(['name' => 'Jana Nováková']);
        $this->em->flush();

        self::assertTrue($this->source->find(new DataSubject([$this->jana], [Id::generate()]))->isEmpty());
    }

    public function testExportsTheRecordsWithTheirPulledPdfs(): void
    {
        $invoice = $this->record(IdokladResource::IssuedInvoices, 51, ['PartnerName' => 'Jana Nováková']);
        $pdf = $this->pdf($invoice);
        $missing = $this->record(IdokladResource::IssuedInvoices, 52, ['PartnerName' => 'Jana Nováková']);
        unlink($this->pdf($missing));
        $foreign = $this->record(IdokladResource::IssuedInvoices, 53, ['PartnerName' => 'Jana Nováková']);
        // Its key names the file of another record, which it never reads.
        $foreign->attachPdf($invoice->id().'.pdf', hash('sha256', 'x'));
        $contact = $this->record(IdokladResource::Contacts, 54, ['CompanyName' => 'Jana']);
        $link = $this->link(IdokladResource::Contacts, 54, $this->jana);
        $run = $this->importRun(['name' => 'Jana Nováková']);
        $other = $this->record(IdokladResource::IssuedInvoices, 55, ['PartnerName' => 'Customer Example a.s.']);
        $this->pdf($other);
        $this->em->flush();
        $this->em->clear();
        $subject = $this->subject();
        $export = new InMemoryPersonalDataExport();

        $this->source->export($subject, $this->source->find($subject), $export);

        self::assertSame(['idoklad_record', 'idoklad_link', 'idoklad_import_run'], array_keys($export->records));
        self::assertEqualsCanonicalizing([$invoice->id(), $missing->id(), $foreign->id(), $contact->id()], array_keys($export->records['idoklad_record']));
        self::assertSame('IssuedInvoices', $export->valuesOf('idoklad_record', $invoice->id())['resource'] ?? null);
        self::assertSame('{"PartnerName":"Jana Nováková"}', $export->valuesOf('idoklad_record', $invoice->id())['payload'] ?? null);
        self::assertSame($this->jana, $export->valuesOf('idoklad_link', $link->id())['target_id'] ?? null);
        self::assertSame($run->id(), array_keys($export->records['idoklad_import_run'])[0]);
        self::assertSame([['record' => 'idoklad_record', 'id' => $invoice->id(), 'name' => 'IssuedInvoices-51.pdf', 'path' => $pdf]], $export->files);
    }

    public function testErasureComesLater(): void
    {
        $this->expectException(\LogicException::class);
        $this->expectExceptionMessageIsOrContains('Erasure of personal data comes in a later release.');

        $this->source->erase($this->subject(), new FoundRecords(), new ErasureContext(Id::generate(), $this->clock->now()));
    }

    private function subject(): DataSubject
    {
        return new DataSubject([$this->jana], [], ['jana.novakova@example.com'], ['Jana Nováková']);
    }

    /**
     * @param array<string, string> $payload
     */
    private function record(IdokladResource $resource, int $externalId, array $payload): IdokladRecord
    {
        $record = new IdokladRecord($resource, $externalId, $payload, $this->clock->now());
        $this->em->persist($record);

        return $record;
    }

    private function link(IdokladResource $resource, int $externalId, string $targetId): IdokladLink
    {
        $link = new IdokladLink($resource, $externalId, $targetId, $this->runId, $this->clock->now());
        $this->em->persist($link);

        return $link;
    }

    /**
     * A run whose report lists one contact with these values.
     *
     * @param array<string, string> $values
     */
    private function importRun(array $values): IdokladImportRun
    {
        $report = new ImportReport();
        $report->add('contacts', 1, ImportOutcome::Created, Id::generate(), [], $values);
        $run = new IdokladImportRun(ImportMode::Run, $this->clock->now());
        $run->finish($this->clock->now(), $report);
        $this->em->persist($run);

        return $run;
    }

    /**
     * Stores a PDF for the record and returns its path.
     */
    private function pdf(IdokladRecord $record): string
    {
        $bytes = "%PDF-1.4\n".$record->id()."\n%%EOF";
        $key = self::getContainer()->get(IdokladFiles::class)->store($record->id(), $bytes);
        $record->attachPdf($key, hash('sha256', $bytes));
        $directory = self::getContainer()->getParameter('app.idoklad_files_dir');
        $path = $directory.'/'.$key;
        $this->paths[] = $path;

        return $path;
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
