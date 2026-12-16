<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Tests\Attachment\Integration\Privacy;

use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use Foresi\Attachment\Application\Attachments;
use Foresi\Attachment\Domain\Attachment;
use Foresi\Attachment\Infrastructure\Storage\DiskAttachmentFiles;
use Foresi\Attachment\Integration\Privacy\AttachmentPersonalData;
use Foresi\Privacy\Contract\PersonalValues;
use Foresi\Privacy\Contract\RecordValues;
use Foresi\Shared\Contract\Privacy\DataSubject;
use Foresi\Shared\Contract\Privacy\ErasureContext;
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
use Symfony\Component\Filesystem\Filesystem;

final class AttachmentPersonalDataTest extends KernelTestCase
{
    private const string USER = '01900000-0000-7000-8000-00000000a001';
    private const string OTHER_USER = '01900000-0000-7000-8000-00000000a002';
    private const string TASK = '01900000-0000-7000-8000-00000000b001';

    private EntityManagerInterface $em;
    private MockClock $clock;
    private string $root;
    private DiskAttachmentFiles $files;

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
        $this->root = sys_get_temp_dir().'/foresi-privacy-attachments-'.bin2hex(random_bytes(4));
        $this->files = new DiskAttachmentFiles($this->root);
    }

    protected function tearDown(): void
    {
        new Filesystem()->remove($this->root);
        Clock::set(new NativeClock());
        parent::tearDown();
    }

    public function testFindsTheAttachmentsTheUserUploadedOrDeleted(): void
    {
        $uploaded = $this->attachment('report.pdf', self::USER);
        $deleted = $this->attachment('plan.pdf', self::OTHER_USER);
        $deleted->delete(self::USER, $this->clock->now());
        $this->attachment('other.pdf', self::OTHER_USER)->delete(self::OTHER_USER, $this->clock->now());
        $this->em->flush();

        self::assertSame([
            'attachment '.$uploaded->id().' user',
            'attachment '.$deleted->id().' user',
        ], $this->found(new DataSubject([], [self::USER])));
    }

    public function testFindsTheAttachmentsInTheOrderOfTheirIdsWhateverOrderTheyWereStoredIn(): void
    {
        $firstId = Id::generate();
        $second = $this->attachment('plan.pdf', self::USER);
        $first = $this->attachment('report.pdf', self::USER, id: $firstId);
        $this->em->flush();

        self::assertSame([
            'attachment '.$first->id().' user',
            'attachment '.$second->id().' user',
        ], $this->found(new DataSubject([], [self::USER])));
    }

    public function testFindsTheAttachmentsWhoseFileNameMentionsThePerson(): void
    {
        $byName = $this->attachment('Contract JANA EXAMPLE.pdf', self::OTHER_USER);
        $byAddress = $this->attachment('mail from jana@example.com.eml', self::OTHER_USER);
        $this->attachment('Contract Jana.pdf', self::OTHER_USER);
        $this->em->flush();

        self::assertSame([
            'attachment '.$byName->id().' mention',
            'attachment '.$byAddress->id().' mention',
        ], $this->found(new DataSubject(['01900000-0000-7000-8000-00000000c001'], [], ['jana@example.com'], ['Jana Example'])));
    }

    public function testAnUploadThatMentionsThePersonIsFoundOnceAsAFileTheOwnerMayDelete(): void
    {
        $upload = $this->attachment('Jana Example.pdf', self::USER);
        $this->em->flush();

        self::assertSame(['attachment '.$upload->id().' mention'], $this->found(new DataSubject([], [self::USER], [], ['Jana Example'])));
        $found = $this->source()->find(new DataSubject([], [self::USER], [], ['Jana Example']))->all()[0];
        self::assertSame(['Jana Example.pdf', true], [$found->label, $found->deletable]);
    }

    public function testErasureDeletesAFileNamedAfterThePersonWhenTheOwnerChoseTo(): void
    {
        $chosen = $this->attachment('CV of Jana Nováková.pdf', self::OTHER_USER, 'cv');
        $kept = $this->attachment('Offer for Jana Nováková.pdf', self::OTHER_USER, 'offer');
        $this->em->flush();
        $path = $this->files->locate($chosen->id(), $chosen->storageKey());
        $subject = new DataSubject(['01900000-0000-7000-8000-00000000c001'], [], [], ['Jana Nováková']);
        $context = new ErasureContext(Id::generate(), $this->clock->now(), [['attachment', $chosen->id()], ['attachment', $kept->id().'-not']]);

        $outcome = $this->source()->erase($subject, $this->source()->find($subject), $context);
        $this->em->flush();
        $this->em->clear();

        self::assertEqualsCanonicalizing(['attachment '.$chosen->id().' deleted', 'attachment '.$kept->id().' erased'], array_map(static fn (RecordErasure $record): string => $record->record.' '.$record->id.' '.$record->result->value, $outcome->records));
        self::assertNull($this->em->find(Attachment::class, $chosen->id()));
        self::assertSame('Offer for [erased].pdf', $this->em->find(Attachment::class, $kept->id())?->fileName());
        self::assertFileExists($path, 'The file goes only once the erasure is stored.');
        foreach ($context->workAfterwards() as $work) {
            $work();
        }
        self::assertFileDoesNotExist($path);
    }

    public function testFindsNothingOfAContactWithoutAUserOrName(): void
    {
        $this->attachment('Jana Example.pdf', self::USER);
        $this->em->flush();

        self::assertSame([], $this->found(new DataSubject(['01900000-0000-7000-8000-00000000c001'], [])));
    }

    public function testExportsTheAttachmentsWithTheirFiles(): void
    {
        $report = $this->attachment('report.pdf', self::USER, 'the report');
        $notes = $this->attachment('notes.txt', self::USER, 'the notes');
        $this->em->flush();
        $this->em->clear();
        $subject = new DataSubject([], [self::USER]);
        $export = new InMemoryPersonalDataExport();

        $this->source()->export($subject, $this->source()->find($subject), $export);

        self::assertSame(['attachment' => [$report->id(), $notes->id()]], array_map(array_keys(...), $export->records));
        $values = $export->valuesOf('attachment', $report->id());
        self::assertNotNull($values);
        self::assertSame('report.pdf', $values['file_name']);
        self::assertSame('task', $values['owner_kind']);
        self::assertSame(self::TASK, $values['owner_id']);
        self::assertSame(self::USER, $values['uploaded_by']);
        self::assertSame('2026-12-14T09:00:00.000000+00:00', $values['created_at']);
        self::assertSame([
            ['record' => 'attachment', 'id' => $report->id(), 'name' => 'report.pdf', 'path' => $this->root.'/'.$report->id()],
            ['record' => 'attachment', 'id' => $notes->id(), 'name' => 'notes.txt', 'path' => $this->root.'/'.$notes->id()],
        ], $export->files);
        self::assertSame('the notes', file_get_contents($export->files[1]['path']));
    }

    public function testLeavesOutAFileThatIsMissingOrChanged(): void
    {
        $missing = $this->attachment('missing.pdf', self::USER);
        $changed = $this->attachment('changed.pdf', self::USER);
        $kept = $this->attachment('kept.pdf', self::USER);
        $this->em->flush();
        unlink($this->root.'/'.$missing->id());
        file_put_contents($this->root.'/'.$changed->id(), 'changed');
        $subject = new DataSubject([], [self::USER]);
        $export = new InMemoryPersonalDataExport();

        $this->source()->export($subject, $this->source()->find($subject), $export);

        self::assertCount(3, $export->records['attachment']);
        self::assertSame([$kept->id()], array_column($export->files, 'id'));
    }

    public function testExportsNothingForNothingFound(): void
    {
        $this->attachment('report.pdf', self::USER);
        $this->em->flush();
        $export = new InMemoryPersonalDataExport();

        $this->source()->export(new DataSubject([], [self::USER]), new FoundRecords(), $export);

        self::assertSame([], $export->records);
        self::assertSame([], $export->files);
    }

    public function testExportsOnlyTheRecordsItIsGiven(): void
    {
        $given = $this->attachment('report.pdf', self::USER);
        $this->attachment('notes.txt', self::USER);
        $this->em->flush();
        $export = new InMemoryPersonalDataExport();

        $this->source()->export(new DataSubject([], [self::USER]), new FoundRecords(new FoundRecord('attachment', $given->id(), FoundBy::User)), $export);

        self::assertSame(['attachment' => [$given->id()]], array_map(array_keys(...), $export->records));
        self::assertSame([$given->id()], array_column($export->files, 'id'));
    }

    public function testErasureKeepsTheAttachmentsAndTheirFilesAndReplacesTheMentionsInTheirNames(): void
    {
        $uploaded = $this->attachment('report.pdf', self::USER, 'report');
        $named = $this->attachment('CV of Jana Nováková.pdf', self::OTHER_USER, 'cv');
        $deleted = $this->attachment('notes.txt', self::OTHER_USER);
        $deleted->delete(self::USER, $this->clock->now());
        $other = $this->attachment('Jana N.txt', self::OTHER_USER);
        $this->em->flush();
        $subject = new DataSubject([], [self::USER], ['jana@example.com'], ['Jana Nováková']);
        $context = new ErasureContext(Id::generate(), $this->clock->now());

        $outcome = $this->source()->erase($subject, $this->source()->find($subject), $context);
        $this->em->flush();
        $this->em->clear();

        $results = array_map(static fn (RecordErasure $record): string => $record->record.' '.$record->id.' '.$record->result->value, $outcome->records);
        self::assertEqualsCanonicalizing([
            'attachment '.$uploaded->id().' erased',
            'attachment '.$named->id().' erased',
            'attachment '.$deleted->id().' erased',
        ], $results);
        self::assertSame([], $context->workAfterwards());
        $report = $this->em->find(Attachment::class, $uploaded->id());
        self::assertSame('report.pdf', $report?->fileName());
        self::assertSame(self::USER, $report->uploadedBy());
        $cv = $this->em->find(Attachment::class, $named->id());
        self::assertSame('CV of [erased].pdf', $cv?->fileName());
        self::assertSame('cv', file_get_contents($this->files->read($cv->id(), $cv->storageKey(), $cv->sha256())));
        self::assertSame(self::USER, $this->em->find(Attachment::class, $deleted->id())?->deletedBy());
        self::assertSame('Jana N.txt', $this->em->find(Attachment::class, $other->id())?->fileName());
    }

    public function testErasureOfAnAttachmentGoneSinceItWasFoundSaysItIsDeleted(): void
    {
        $gone = Id::generate();
        $named = $this->attachment('CV of Jana Nováková.pdf', self::OTHER_USER);
        $this->em->flush();

        $outcome = $this->source()->erase(new DataSubject([], [self::USER], [], ['Jana Nováková']), new FoundRecords(
            new FoundRecord('attachment', $gone, FoundBy::User),
            new FoundRecord('attachment', $named->id(), FoundBy::Mention),
        ), new ErasureContext(Id::generate(), $this->clock->now()));

        self::assertEquals([RecordErasure::deleted('attachment', $gone), RecordErasure::erased('attachment', $named->id())], $outcome->records);
        self::assertSame('CV of [erased].pdf', $named->fileName(), 'A record gone does not stop the erasure of the next.');
    }

    /**
     * @return list<string> each found record as "kind id reason"
     */
    private function found(DataSubject $subject): array
    {
        return array_map(static fn (FoundRecord $found): string => $found->record.' '.$found->id.' '.$found->by->value, $this->source()->find($subject)->all());
    }

    private function source(): AttachmentPersonalData
    {
        return new AttachmentPersonalData($this->em, self::getContainer()->get(RecordValues::class), $this->files, self::getContainer()->get(PersonalValues::class), self::getContainer()->get(Attachments::class));
    }

    private function attachment(string $fileName, string $uploadedBy, string $content = 'content', ?string $id = null): Attachment
    {
        $id ??= Id::generate();
        $source = (string) tempnam(sys_get_temp_dir(), 'upload');
        file_put_contents($source, $content);
        $key = $this->files->store($id, $source);
        unlink($source);
        $attachment = new Attachment($id, 'task', self::TASK, $fileName, 'application/octet-stream', \strlen($content), hash('sha256', $content), $key, $uploadedBy, $this->clock->now());
        $this->em->persist($attachment);

        return $attachment;
    }
}
