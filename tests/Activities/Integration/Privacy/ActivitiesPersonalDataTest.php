<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Tests\Activities\Integration\Privacy;

use Foresi\Activities\Application\Api\CreateActivityInput;
use Foresi\Activities\Domain\Activity;
use Foresi\Activities\Integration\Privacy\ActivitiesPersonalData;
use Foresi\Attachment\Application\AttachmentFiles;
use Foresi\Attachment\Application\Attachments;
use Foresi\Attachment\Domain\Attachment;
use Foresi\Identity\Domain\Membership;
use Foresi\Identity\Domain\Role;
use Foresi\Privacy\Contract\RecordValues;
use Foresi\Shared\Contract\Privacy\DataSubject;
use Foresi\Shared\Contract\Privacy\ErasureContext;
use Foresi\Shared\Contract\Privacy\FoundBy;
use Foresi\Shared\Contract\Privacy\FoundRecord;
use Foresi\Shared\Contract\Privacy\FoundRecords;
use Foresi\Shared\Domain\Id;
use Foresi\Tests\Activities\Support\ActivitiesTestCase;
use Foresi\Tests\Support\Privacy\InMemoryPersonalDataExport;

/**
 * The activities a person's request finds: linked to their contact, owned or
 * created by their user, or mentioning them, with their attached files.
 */
final class ActivitiesPersonalDataTest extends ActivitiesTestCase
{
    private string $janaId;
    private Membership $member;

    protected function setUp(): void
    {
        parent::setUp();
        $this->janaId = Id::generate();
        $this->contacts->add($this->janaId, 'Jana Nováková');
        $this->deals->add($this->janaId, 'A deal with the same id');
        $this->member = $this->person('jana.novakova@example.com', Role::Member);
        $this->em->flush();
    }

    public function testItFindsTheActivitiesByEachReason(): void
    {
        $linked = $this->activity('Kick-off', links: [['kind' => 'contact', 'id' => $this->janaId]]);
        $linkedAndOwned = $this->activity('Review', links: [['kind' => 'contact', 'id' => $this->janaId], ['kind' => 'contact', 'id' => $this->contactId]], owner: $this->member->user()->id());
        $owned = $this->activity('Planning', owner: $this->member->user()->id());
        $this->signIn($this->member);
        $created = $this->activity('Workshop', owner: $this->owner->user()->id());
        $this->signIn($this->owner);
        $inSubject = $this->activity('Lunch with JANA Nováková');
        $inBody = $this->activity('Call', body: 'Write to jana.novakova@example.com about the offer.');
        $inOutcome = $this->activity('Visit', outcome: 'Jana Nováková signed.');
        $this->activity('Deal review', links: [['kind' => 'deal', 'id' => $this->janaId]]);
        $this->activity('Unrelated', body: 'Jana N. may join.');

        $found = $this->source()->find($this->jana());

        self::assertCount(7, $found);
        self::assertSame([ActivitiesPersonalData::ACTIVITY], array_values(array_unique(array_map(static fn (FoundRecord $record): string => $record->record, $found->all()))));
        self::assertSame(FoundBy::Contact, $this->reason($found, $linked));
        self::assertSame(FoundBy::Contact, $this->reason($found, $linkedAndOwned));
        self::assertSame(FoundBy::User, $this->reason($found, $owned));
        self::assertSame(FoundBy::User, $this->reason($found, $created));
        self::assertSame(FoundBy::Mention, $this->reason($found, $inSubject));
        self::assertSame(FoundBy::Mention, $this->reason($found, $inBody));
        self::assertSame(FoundBy::Mention, $this->reason($found, $inOutcome));
    }

    public function testItFindsNothingOfAnotherPerson(): void
    {
        $this->activity('Kick-off', links: [['kind' => 'contact', 'id' => $this->janaId]]);

        self::assertTrue($this->source()->find(new DataSubject([Id::generate()], [Id::generate()], ['nobody@example.com'], ['Nobody Example']))->isEmpty());
        self::assertTrue($this->source()->find(new DataSubject([Id::generate()], []))->isEmpty());
    }

    public function testItExportsTheActivitiesWithTheirLinksAndFiles(): void
    {
        $activity = $this->activity('Kick-off', body: 'Agenda', links: [['kind' => 'contact', 'id' => $this->janaId], ['kind' => 'contact', 'id' => $this->contactId]]);
        $other = $this->activity('Unrelated');
        $lost = $this->attach($activity, 'lost.txt', 'gone');
        unlink(self::getContainer()->get(AttachmentFiles::class)->locate($lost->id(), $lost->storageKey()));
        $recording = $this->attach($activity, 'recording.txt', 'minutes');
        $this->attach($other, 'other.txt', 'not hers');
        $export = new InMemoryPersonalDataExport();

        $this->source()->export($this->jana(), new FoundRecords(new FoundRecord(ActivitiesPersonalData::ACTIVITY, $activity->id(), FoundBy::Contact)), $export);

        $values = $export->valuesOf(ActivitiesPersonalData::ACTIVITY, $activity->id());
        self::assertNotNull($values);
        self::assertSame('Kick-off', $values['subject']);
        self::assertSame('Agenda', $values['body']);
        self::assertSame($this->owner->user()->id(), $values['owner_user_id']);
        $links = [['kind' => 'contact', 'id' => $this->janaId], ['kind' => 'contact', 'id' => $this->contactId]];
        usort($links, static fn (array $a, array $b): int => $a['id'] <=> $b['id']);
        self::assertSame($links, $values['links']);
        self::assertCount(1, $export->records[ActivitiesPersonalData::ACTIVITY]);
        self::assertCount(1, $export->files);
        self::assertSame(['record' => ActivitiesPersonalData::ACTIVITY, 'id' => $recording->id(), 'name' => 'recording.txt'], array_diff_key($export->files[0], ['path' => true]));
        self::assertSame('minutes', file_get_contents($export->files[0]['path']));
    }

    public function testAnActivityWithoutLinksExportsNone(): void
    {
        $activity = $this->activity('Note to self', links: []);
        $export = new InMemoryPersonalDataExport();

        $this->source()->export($this->jana(), new FoundRecords(new FoundRecord(ActivitiesPersonalData::ACTIVITY, $activity->id(), FoundBy::User)), $export);

        self::assertSame([], $export->valuesOf(ActivitiesPersonalData::ACTIVITY, $activity->id())['links'] ?? null);
    }

    public function testErasureComesLater(): void
    {
        $this->expectException(\LogicException::class);
        $this->expectExceptionMessageIsOrContains('Erasure of personal data comes in a later release.');

        $this->source()->erase($this->jana(), new FoundRecords(), new ErasureContext(Id::generate(), $this->clock->now()));
    }

    private function source(): ActivitiesPersonalData
    {
        $container = self::getContainer();

        return new ActivitiesPersonalData($this->em, $container->get(RecordValues::class), $container->get(Attachments::class), $container->get(AttachmentFiles::class));
    }

    private function jana(): DataSubject
    {
        return new DataSubject([$this->janaId], [$this->member->user()->id()], ['jana.novakova@example.com'], ['Jana Nováková']);
    }

    private function reason(FoundRecords $found, Activity $activity): ?FoundBy
    {
        foreach ($found->all() as $record) {
            if ($record->id === $activity->id()) {
                return $record->by;
            }
        }

        return null;
    }

    /**
     * @param list<array{kind: string, id: string}>|null $links
     */
    private function activity(string $subject, string $body = '', ?string $outcome = null, ?array $links = null, ?string $owner = null): Activity
    {
        return $this->activities()->create(new CreateActivityInput(
            $this->type('meeting')->id(),
            $subject,
            $body,
            done: true,
            doneAt: '2026-11-20T10:00:00+00:00',
            outcome: $outcome,
            links: $links ?? [['kind' => 'contact', 'id' => $this->contactId]],
            ownerUserId: $owner,
        ));
    }

    private function attach(Activity $activity, string $name, string $content): Attachment
    {
        $id = Id::generate();
        $source = tempnam(sys_get_temp_dir(), 'privacy');
        self::assertIsString($source);
        file_put_contents($source, $content);
        $key = self::getContainer()->get(AttachmentFiles::class)->store($id, $source);
        unlink($source);
        $attachment = new Attachment($id, Activity::ATTACHMENT_KIND, $activity->id(), $name, 'text/plain', \strlen($content), hash('sha256', $content), $key, $this->owner->user()->id(), $this->clock->now());
        $this->em->persist($attachment);
        $this->em->flush();

        return $attachment;
    }
}
