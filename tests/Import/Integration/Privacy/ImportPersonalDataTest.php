<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Tests\Import\Integration\Privacy;

use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use Foresi\Import\Application\ImportFiles;
use Foresi\Import\Domain\Import;
use Foresi\Import\Domain\ImportMissingRecord;
use Foresi\Import\Domain\ImportRow;
use Foresi\Import\Integration\Privacy\ImportPersonalData;
use Foresi\Privacy\Contract\PersonalValues;
use Foresi\Privacy\Contract\RecordValues;
use Foresi\Shared\Contract\Privacy\DataSubject;
use Foresi\Shared\Contract\Privacy\ErasureContext;
use Foresi\Shared\Contract\Privacy\ErasureOutcome;
use Foresi\Shared\Contract\Privacy\FoundBy;
use Foresi\Shared\Contract\Privacy\FoundRecord;
use Foresi\Shared\Contract\Privacy\FoundRecords;
use Foresi\Shared\Contract\Privacy\RecordErasure;
use Foresi\Shared\Domain\Id;
use Foresi\Tests\Support\Privacy\InMemoryPersonalDataExport;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Clock\Clock;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Clock\NativeClock;

final class ImportPersonalDataTest extends KernelTestCase
{
    private const array SETTINGS = ['format' => 'csv', 'encoding' => 'utf-8', 'delimiter' => ';', 'sheet' => null, 'headerRow' => 1];

    private EntityManagerInterface $em;
    private ImportFiles $files;
    private MockClock $clock;
    private string $user;

    /** @var list<string> */
    private array $stored = [];

    protected function setUp(): void
    {
        self::bootKernel();
        $container = self::getContainer();
        $this->em = $container->get('doctrine.orm.entity_manager');
        $tool = new SchemaTool($this->em);
        $metadata = $this->em->getMetadataFactory()->getAllMetadata();
        $tool->dropSchema($metadata);
        $tool->createSchema($metadata);
        $this->clock = new MockClock('2026-12-01 09:00:00', 'UTC');
        Clock::set($this->clock);
        $this->files = $container->get(ImportFiles::class);
        $this->user = Id::generate();
    }

    protected function tearDown(): void
    {
        foreach ($this->stored as $key) {
            $this->files->delete($key);
        }
        Clock::set(new NativeClock());
        parent::tearDown();
    }

    public function testItFindsTheImportsThePersonUploadedAndTheOnesNamedAfterThem(): void
    {
        $uploaded = $this->import('contacts.csv', $this->user);
        $named = $this->import('Jana Nováková - contacts.csv', Id::generate());
        $this->import('other.csv', Id::generate());
        $this->em->flush();

        $found = $this->source()->find($this->subject());

        self::assertEquals([
            new FoundRecord('import', $uploaded->id(), FoundBy::User),
            new FoundRecord('import', $named->id(), FoundBy::Mention),
        ], $found->all());
    }

    public function testItFindsTheRowsAndMissingRecordsThatMentionThePerson(): void
    {
        $import = $this->import('other.csv', Id::generate());
        $read = $this->persist(new ImportRow($import, 2, 0, ['Jana Nováková', '+420 000 000 000']));
        $replaced = $this->persist(new ImportRow($import, 3, 0, ['Someone Else', 'someone@example.com']));
        $replaced->record(Id::generate(), ['email' => 'JANA@example.com']);
        $this->persist(new ImportRow($import, 4, 0, ['Other Person', 'other@example.com']))->record(Id::generate(), ['name' => 'Jana']);
        $missing = $this->persist(new ImportMissingRecord($import, 0, Id::generate()));
        $missing->archived(['note' => 'Call Jana Nováková today']);
        $capital = $this->persist(new ImportMissingRecord($import, 0, Id::generate()));
        $capital->archived(['name' => 'šárka example']);
        $this->persist(new ImportMissingRecord($import, 0, Id::generate()))->archived(['name' => 'Jana Novák']);
        $this->persist(new ImportMissingRecord($import, 0, Id::generate()));
        $this->em->flush();

        $found = $this->source()->find($this->subject());

        $rows = $found->of('import_row');
        usort($rows, static fn (FoundRecord $a, FoundRecord $b): int => [$a->id === $replaced->id()] <=> [$b->id === $replaced->id()]);
        self::assertEquals([
            new FoundRecord('import_row', $read->id(), FoundBy::Mention),
            new FoundRecord('import_row', $replaced->id(), FoundBy::Mention),
        ], $rows);
        $records = $found->of('import_missing_record');
        usort($records, static fn (FoundRecord $a, FoundRecord $b): int => [$a->id === $capital->id()] <=> [$b->id === $capital->id()]);
        self::assertEquals([
            new FoundRecord('import_missing_record', $missing->id(), FoundBy::Mention),
            new FoundRecord('import_missing_record', $capital->id(), FoundBy::Mention),
        ], $records);
        self::assertCount(4, $found);
    }

    public function testASubjectKnownOnlyByAContactFindsNothingButMentions(): void
    {
        $this->import('contacts.csv', $this->user);
        $named = $this->import('Jana Nováková.csv', Id::generate());
        $this->em->flush();

        self::assertEquals([new FoundRecord('import', $named->id(), FoundBy::Mention)], $this->source()->find(new DataSubject([Id::generate()], [], [], ['Jana Nováková']))->all());
        self::assertTrue($this->source()->find(new DataSubject([Id::generate()], []))->isEmpty());
    }

    public function testItExportsTheImportsWithTheirFilesWhileTheyAreKept(): void
    {
        $kept = $this->import('contacts.csv', $this->user, 'Name;E-mail');
        $purged = $this->import('older.csv', $this->user);
        $gone = $this->import('gone.csv', $this->user, 'Name');
        $this->files->delete((string) $gone->fileKey());
        $row = $this->persist(new ImportRow($purged, 2, 0, ['Jana Nováková']));
        $missing = $this->persist(new ImportMissingRecord($purged, 0, Id::generate()));
        $missing->archived(['name' => 'Jana Nováková']);
        $this->em->flush();
        $this->em->clear();

        $found = $this->source()->find($this->subject());
        $export = new InMemoryPersonalDataExport();
        $this->source()->export($this->subject(), $found, $export);

        self::assertSame(['import', 'import_row', 'import_missing_record'], array_keys($export->records));
        self::assertSame(['name' => 'Jana Nováková'], $export->valuesOf('import_missing_record', $missing->id())['before'] ?? null);
        self::assertCount(3, $export->records['import']);
        self::assertSame('contacts.csv', $export->valuesOf('import', $kept->id())['original_name'] ?? null);
        self::assertSame(['Jana Nováková'], $export->valuesOf('import_row', $row->id())['raw'] ?? null);
        self::assertSame([['record' => 'import', 'id' => $kept->id(), 'name' => 'contacts.csv', 'path' => $this->files->path((string) $kept->fileKey())]], $export->files);
        self::assertSame('Name;E-mail', file_get_contents($export->files[0]['path']));
    }

    public function testErasureRemovesTheRowsThatMentionThePersonAndTheFileOfTheirImportOnceItIsStored(): void
    {
        $import = $this->import('people.csv', Id::generate(), "Name\nJana Nováková\nPetr Example");
        $path = $this->files->path((string) $import->fileKey());
        $row = $this->persist(new ImportRow($import, 2, 0, ['Jana Nováková']));
        $other = $this->persist(new ImportRow($import, 3, 0, ['Petr Example']));
        $missing = $this->persist(new ImportMissingRecord($import, 0, Id::generate()));
        $missing->archived(['name' => 'Jana Nováková']);
        $this->em->flush();
        $found = $this->source()->find($this->subject());
        $context = new ErasureContext('request', $this->clock->now());

        $outcome = $this->source()->erase($this->subject(), $found, $context);
        $this->em->flush();
        $this->em->clear();

        self::assertEquals(new ErasureOutcome(
            RecordErasure::deleted('import_row', $row->id()),
            RecordErasure::deleted('import_missing_record', $missing->id()),
        ), $outcome);
        self::assertNull($this->em->find(ImportRow::class, $row->id()));
        self::assertNull($this->em->find(ImportMissingRecord::class, $missing->id()));
        self::assertNotNull($this->em->find(ImportRow::class, $other->id()));
        $stored = $this->em->find(Import::class, $import->id());
        self::assertNotNull($stored);
        self::assertNull($stored->fileKey());
        self::assertFileExists($path, 'The file goes only once the erasure is stored.');

        foreach ($context->workAfterwards() as $work) {
            $work();
        }

        self::assertFileDoesNotExist($path);
    }

    public function testErasureRemovesTheFileOfEveryImportWhoseRowsMentionThePersonOnce(): void
    {
        $first = $this->import('first.csv', Id::generate(), "Name\nJana Nováková");
        $second = $this->import('second.csv', Id::generate(), "Name\nJana Nováková");
        $purged = $this->import('purged.csv', Id::generate());
        $third = $this->import('third.csv', Id::generate(), 'Name');
        $paths = [$this->files->path((string) $first->fileKey()), $this->files->path((string) $second->fileKey()), $this->files->path((string) $third->fileKey())];
        $this->persist(new ImportRow($first, 2, 0, ['Jana Nováková']));
        $this->persist(new ImportRow($first, 3, 0, ['jana@example.com']));
        $this->persist(new ImportRow($second, 2, 0, ['Jana Nováková']));
        $this->persist(new ImportMissingRecord($purged, 0, Id::generate()))->archived(['name' => 'Jana Nováková']);
        $this->persist(new ImportMissingRecord($third, 0, Id::generate()))->archived(['name' => 'Jana Nováková']);
        $this->em->flush();
        $context = new ErasureContext('request', $this->clock->now());

        $this->source()->erase($this->subject(), $this->source()->find($this->subject()), $context);
        $this->em->flush();
        $this->em->clear();

        self::assertNull($this->em->find(Import::class, $first->id())?->fileKey());
        self::assertNull($this->em->find(Import::class, $second->id())?->fileKey());
        self::assertNull($this->em->find(Import::class, $third->id())?->fileKey());
        self::assertCount(3, $context->workAfterwards(), 'One file of each import that has one; the purged import has none.');
        foreach ($context->workAfterwards() as $work) {
            $work();
        }
        foreach ($paths as $path) {
            self::assertFileDoesNotExist($path);
        }
    }

    public function testErasureTakesThePersonOutOfTheImportsTheyUploadedOrThatNameThem(): void
    {
        $uploaded = $this->import('contacts.csv', $this->user, 'Name');
        $named = $this->import('Jana Nováková - contacts.csv', Id::generate());
        $this->em->flush();
        $context = new ErasureContext('request', $this->clock->now());

        $outcome = $this->source()->erase($this->subject(), $this->source()->find($this->subject()), $context);
        $this->em->flush();
        $this->em->clear();

        self::assertEquals(new ErasureOutcome(
            RecordErasure::erased('import', $uploaded->id()),
            RecordErasure::erased('import', $named->id()),
        ), $outcome);
        $kept = $this->em->find(Import::class, $uploaded->id());
        self::assertSame($this->user, $kept?->actorUserId());
        self::assertSame('contacts.csv', $kept->originalName());
        self::assertNotNull($kept->fileKey());
        self::assertSame('[erased] - contacts.csv', $this->em->find(Import::class, $named->id())?->originalName());
        self::assertSame([], $context->workAfterwards());
    }

    public function testErasureOfARecordThatIsGoneSaysItIsDeleted(): void
    {
        $gone = Id::generate();
        $uploaded = $this->import('contacts.csv', $this->user);
        $this->em->flush();

        $outcome = $this->source()->erase($this->subject(), new FoundRecords(new FoundRecord('import', $gone, FoundBy::User), new FoundRecord('import', $uploaded->id(), FoundBy::User)), new ErasureContext('request', $this->clock->now()));

        self::assertEquals(new ErasureOutcome(RecordErasure::deleted('import', $gone), RecordErasure::erased('import', $uploaded->id())), $outcome);
    }

    private function source(): ImportPersonalData
    {
        $values = self::getContainer()->get(RecordValues::class);

        return new ImportPersonalData($this->em, $values, $this->files, self::getContainer()->get(PersonalValues::class));
    }

    private function subject(): DataSubject
    {
        return new DataSubject([], [$this->user], ['jana@example.com'], ['Jana Nováková', 'Šárka Example']);
    }

    /**
     * An import whose file holds the content, or none when it was purged.
     */
    private function import(string $name, string $user, ?string $content = null): Import
    {
        $key = null;
        if (null !== $content) {
            $source = tempnam(sys_get_temp_dir(), 'import');
            self::assertIsString($source);
            file_put_contents($source, $content);
            $key = $this->files->store($source, $name);
            unlink($source);
            $this->stored[] = $key;
        }

        return $this->persist(new Import('party', $key, $name, self::SETTINGS, $user, $this->clock->now()));
    }

    /**
     * @template T of object
     *
     * @param T $entity
     *
     * @return T
     */
    private function persist(object $entity): object
    {
        $this->em->persist($entity);

        return $entity;
    }
}
