<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Tests\Work\Integration\Privacy;

use Foresi\Attachment\Application\AttachmentFiles;
use Foresi\Attachment\Application\Attachments;
use Foresi\Attachment\Domain\Attachment;
use Foresi\Identity\Domain\Membership;
use Foresi\Party\Domain\Party;
use Foresi\Privacy\Contract\PersonalValues;
use Foresi\Privacy\Contract\RecordValues;
use Foresi\Shared\Contract\Privacy\DataSubject;
use Foresi\Shared\Contract\Privacy\ErasureContext;
use Foresi\Shared\Contract\Privacy\ErasureOutcome;
use Foresi\Shared\Contract\Privacy\FoundBy;
use Foresi\Shared\Contract\Privacy\FoundRecord;
use Foresi\Shared\Contract\Privacy\FoundRecords;
use Foresi\Shared\Contract\Privacy\PersonalDataSource;
use Foresi\Shared\Contract\Privacy\RecordErasure;
use Foresi\Shared\Domain\Id;
use Foresi\Shared\Domain\Schedule\Recurrence;
use Foresi\Shared\Domain\Schedule\RecurrenceEnd;
use Foresi\Shared\Domain\Schedule\RecurrenceUnit;
use Foresi\Tests\Support\Privacy\InMemoryPersonalDataExport;
use Foresi\Tests\Work\Application\WorkTestCase;
use Foresi\Timesheet\Domain\ProjectTimeFields;
use Foresi\Work\Domain\CommentMention;
use Foresi\Work\Domain\Notification;
use Foresi\Work\Domain\NotificationKind;
use Foresi\Work\Domain\Priority;
use Foresi\Work\Domain\Project;
use Foresi\Work\Domain\ProjectStatus;
use Foresi\Work\Domain\RecurringTask;
use Foresi\Work\Domain\RecurringTaskTemplate;
use Foresi\Work\Domain\StatusType;
use Foresi\Work\Domain\Task;
use Foresi\Work\Domain\TaskComment;
use Foresi\Work\Domain\TaskWatcher;
use Foresi\Work\Domain\WorkflowTemplate;
use Foresi\Work\Domain\WorkShare;
use Foresi\Work\Integration\Privacy\WorkPersonalData;

final class WorkPersonalDataTest extends WorkTestCase
{
    private Party $client;
    private Project $internal;
    private ProjectStatus $status;
    private int $position = 0;

    /** @var list<string> the storage keys of the files the test attached */
    private array $stored = [];

    protected function setUp(): void
    {
        parent::setUp();
        $client = $this->guest->party();
        self::assertInstanceOf(Party::class, $client);
        $this->client = $client;
        $this->internal = $this->persist(new Project('Internal', null, WorkflowTemplate::Simple, $this->userOf($this->owner), $this->clock->now()));
        $this->status = $this->persist(new ProjectStatus($this->internal, 'To do', StatusType::Open, 0));
    }

    protected function tearDown(): void
    {
        foreach ($this->stored as $key) {
            self::getContainer()->get(AttachmentFiles::class)->remove($key);
        }
        parent::tearDown();
    }

    public function testItFindsTheProjectsOfTheClientTheCreatorAndTheMentions(): void
    {
        $forClient = $this->namedProject('Client work', $this->client, $this->owner);
        $own = $this->namedProject('Own work', null, $this->member);
        $mentioning = $this->namedProject('Launch', null, $this->owner);
        $mentioning->describe('Ask MEMBER@example.com about the copy.');
        $named = $this->namedProject('Onboarding of Marek Member', null, $this->owner);
        $this->namedProject('Other work', null, $this->owner)->describe('Nobody we know.');
        $this->em->flush();

        $found = $this->source()->find($this->subject());

        self::assertEquals([
            new FoundRecord('project', $forClient->id(), FoundBy::Contact),
            new FoundRecord('project', $own->id(), FoundBy::User),
            new FoundRecord('project', $mentioning->id(), FoundBy::Mention),
            new FoundRecord('project', $named->id(), FoundBy::Mention),
        ], $this->sorted($found->of('project'), [$forClient, $own, $mentioning, $named]));
        self::assertCount(class_exists(ProjectTimeFields::class) ? 5 : 4, $found, 'The four projects, and the time fields of the one for the client when the timesheet module is installed.');
    }

    public function testItFindsTheTasksOfTheResponsibleTheCreatorAndTheMentions(): void
    {
        $assigned = $this->task('Draft', $this->owner, $this->member);
        $byGuest = $this->task('Print', $this->owner, $this->guest);
        $created = $this->task('Review', $this->member);
        $titled = $this->task('Call Marek Member', $this->owner);
        $described = $this->task('Call', $this->owner);
        $described->describe('Jana Nováková knows.');
        $this->task('Other', $this->owner, $this->owner)->describe('Marek is someone else.');
        $this->em->flush();

        $found = $this->source()->find($this->subject());

        self::assertEquals([
            new FoundRecord('task', $assigned->id(), FoundBy::User),
            new FoundRecord('task', $byGuest->id(), FoundBy::Contact),
            new FoundRecord('task', $created->id(), FoundBy::User),
            new FoundRecord('task', $titled->id(), FoundBy::Mention),
            new FoundRecord('task', $described->id(), FoundBy::Mention),
        ], $this->sorted($found->of('task'), [$assigned, $byGuest, $created, $titled, $described]));
        self::assertCount(5, $found);
    }

    public function testItFindsTheCommentsAndWhatLinksAMembership(): void
    {
        $task = $this->task('Other', $this->owner, $this->owner);
        $written = $this->persist(new TaskComment($task, $this->member, 'Done.', false, $this->clock->now()));
        $mentioning = $this->persist(new TaskComment($task, $this->owner, 'Thanks, MAREK member!', false, $this->clock->now()));
        $mentioned = $this->persist(new TaskComment($task, $this->owner, 'See the notes.', false, $this->clock->now()));
        $this->persist(new CommentMention($mentioned, $this->owner));
        $mention = $this->persist(new CommentMention($mentioned, $this->member));
        $watcher = $this->persist(new TaskWatcher($task, $this->guest));
        $this->persist(new TaskWatcher($task, $this->owner));
        $share = $this->persist(WorkShare::of($this->internal, $this->guest, $this->clock->now()));
        $this->persist(WorkShare::of($this->internal, $this->owner, $this->clock->now()));
        $notification = $this->persist(new Notification($this->member, $task, NotificationKind::Assigned, $this->owner, $this->clock->now()));
        $this->persist(new Notification($this->owner, $task, NotificationKind::Commented, $this->member, $this->clock->now()));
        $this->em->flush();

        $found = $this->source()->find($this->subject());

        self::assertEquals([
            new FoundRecord('task_comment', $written->id(), FoundBy::User),
            new FoundRecord('task_comment', $mentioning->id(), FoundBy::Mention),
        ], $found->of('task_comment'));
        self::assertEquals([new FoundRecord('comment_mention', $mention->id(), FoundBy::User)], $found->of('comment_mention'));
        self::assertEquals([new FoundRecord('task_watcher', $watcher->id(), FoundBy::Contact)], $found->of('task_watcher'));
        self::assertEquals([new FoundRecord('work_share', $share->id(), FoundBy::Contact)], $found->of('work_share'));
        self::assertEquals([new FoundRecord('notification', $notification->id(), FoundBy::User)], $found->of('notification'));
        self::assertCount(6, $found);
    }

    public function testItFindsTheRecurringTasksOfTheResponsibleTheOwnerTheWatchersAndTheMentions(): void
    {
        $responsible = $this->recurring('Weekly', $this->owner, responsible: $this->member);
        $owned = $this->recurring('Monthly', $this->member);
        $watched = $this->recurring('Daily', $this->owner, watchers: [$this->owner->id(), $this->guest->id()]);
        $subtask = $this->recurring('Report', $this->owner, subtasks: ['Send it to marek member']);
        $field = $this->recurring('Plan', $this->owner, customFields: ['note' => 'Ask Jana Nováková first', 'size' => 3]);
        $described = $this->recurring('Sync', $this->owner, description: 'With member@example.com');
        $titled = $this->recurring('One to one with Marek Member', $this->owner);
        $this->recurring('Other', $this->owner, watchers: [$this->owner->id()], subtasks: ['Marek'], customFields: ['note' => 'Jana', 'name' => 'jana novakova']);
        $this->em->flush();

        $found = $this->source()->find($this->subject());

        self::assertEquals([
            new FoundRecord('recurring_task', $responsible->id(), FoundBy::User),
            new FoundRecord('recurring_task', $owned->id(), FoundBy::User),
            new FoundRecord('recurring_task', $watched->id(), FoundBy::Contact),
            new FoundRecord('recurring_task', $subtask->id(), FoundBy::Mention),
            new FoundRecord('recurring_task', $field->id(), FoundBy::Mention),
            new FoundRecord('recurring_task', $described->id(), FoundBy::Mention),
            new FoundRecord('recurring_task', $titled->id(), FoundBy::Mention),
        ], $this->sorted($found->of('recurring_task'), [$responsible, $owned, $watched, $subtask, $field, $described, $titled]));
        self::assertCount(7, $found);
    }

    public function testAFoundProjectBringsTheCustomFieldsOtherModulesAddToIt(): void
    {
        if (!class_exists(ProjectTimeFields::class)) {
            self::markTestSkipped('The timesheet module is not installed.');
        }
        $forClient = $this->namedProject('Client work', $this->client, $this->owner);
        $this->persist(new ProjectTimeFields($this->internal->id(), false));
        $this->em->flush();
        $this->em->clear();

        $found = $this->source()->find($this->subject());

        self::assertEquals([new FoundRecord('project_time_field', $forClient->id(), FoundBy::Contact)], $found->of('project_time_field'));
        self::assertCount(2, $found);

        $export = $this->export($found);
        self::assertTrue($export->valuesOf('project_time_field', $forClient->id())['billable_by_default'] ?? null);
    }

    public function testASubjectKnownOnlyByAUserFindsNoMentions(): void
    {
        $this->task('Call Marek Member', $this->owner);
        $created = $this->task('Review', $this->member);
        $this->em->flush();

        $found = $this->source()->find(new DataSubject([], [$this->userOf($this->member)]));

        self::assertEquals([new FoundRecord('task', $created->id(), FoundBy::User)], $found->all());
    }

    public function testAnUnknownPersonFindsNothing(): void
    {
        $this->task('Call Marek Member', $this->owner, $this->member);
        $this->em->flush();

        self::assertTrue($this->source()->find(new DataSubject(['00000000-0000-4000-8000-000000000001'], [], ['nobody@example.com'], ['Nobody Known']))->isEmpty());
    }

    public function testItExportsTheValuesOfEveryFoundRecord(): void
    {
        $task = $this->task('Draft', $this->owner, $this->member);
        $comment = $this->persist(new TaskComment($task, $this->member, 'Done.', true, $this->clock->now()));
        $recurring = $this->recurring('Report', $this->member, subtasks: ['Send it']);
        $watcher = $this->persist(new TaskWatcher($task, $this->guest));
        $this->em->flush();
        $this->em->clear();

        $found = $this->source()->find($this->subject());
        $export = $this->export($found);

        self::assertSame(['task', 'task_comment', 'task_watcher', 'recurring_task'], array_keys($export->records));
        self::assertSame('Draft', $export->valuesOf('task', $task->id())['title'] ?? null);
        self::assertSame($this->member->id(), $export->valuesOf('task', $task->id())['responsible_id'] ?? null);
        self::assertSame('Done.', $export->valuesOf('task_comment', $comment->id())['body'] ?? null);
        self::assertTrue($export->valuesOf('task_comment', $comment->id())['internal'] ?? null);
        self::assertSame(['Send it'], $export->valuesOf('recurring_task', $recurring->id())['subtasks'] ?? null);
        self::assertSame($this->guest->id(), $export->valuesOf('task_watcher', $watcher->id())['membership_id'] ?? null);
        self::assertCount(4, $found);
        self::assertSame([], $export->files);
    }

    public function testItExportsTheFilesAttachedToTheFoundTasksAndComments(): void
    {
        $task = $this->task('Draft', $this->member);
        $comment = $this->persist(new TaskComment($task, $this->member, 'See the brief.', false, $this->clock->now()));
        $other = $this->task('Other', $this->owner);
        $brief = $this->attach('task', $task->id(), 'brief.txt', 'The brief');
        $old = $this->attach('task', $task->id(), 'old.txt', 'Old');
        $old->delete($this->userOf($this->owner), $this->clock->now());
        $notes = $this->attach('task_comment', $comment->id(), 'notes.txt', 'Notes');
        $changed = $this->attach('task_comment', $comment->id(), 'changed.txt', 'Before');
        $this->attach('task', $other->id(), 'other.txt', 'Other');
        $this->em->flush();
        $files = self::getContainer()->get(AttachmentFiles::class);
        file_put_contents($files->locate($changed->id(), $changed->storageKey()), 'After');

        $export = $this->export($this->source()->find($this->subject()));

        $exported = array_map(static fn (array $file): array => [$file['record'], $file['id'], $file['name'], (string) file_get_contents($file['path'])], $export->files);
        sort($exported);
        $expected = [
            ['task', $brief->id(), 'brief.txt', 'The brief'],
            ['task', $old->id(), 'old.txt', 'Old'],
            ['task_comment', $notes->id(), 'notes.txt', 'Notes'],
        ];
        sort($expected);
        self::assertSame($expected, $exported);
    }

    public function testItExportsOnlyTheRecordsItIsGiven(): void
    {
        $task = $this->task('Draft', $this->owner, $this->member);
        $this->task('Review', $this->member);
        $this->em->flush();

        $export = $this->export(new FoundRecords(new FoundRecord('task', $task->id(), FoundBy::User)));

        self::assertSame([$task->id()], array_keys($export->records['task'] ?? []));
        self::assertCount(1, $export->records);
    }

    public function testErasureKeepsTheWorkOfThePersonAndReplacesTheMentions(): void
    {
        $assigned = $this->task('Draft for Marek Member', $this->owner, $this->member);
        $assigned->describe('Ask member@example.com, then Jana Nováková.');
        $byGuest = $this->task('Print', $this->owner, $this->guest);
        $written = $this->persist(new TaskComment($assigned, $this->member, 'Done, MAREK MEMBER.', false, $this->clock->now()));
        $mentioning = $this->persist(new TaskComment($assigned, $this->owner, 'Thanks, Marek Member!', false, $this->clock->now()));
        $other = $this->task('Other', $this->owner, $this->owner);
        $other->describe('Marek is someone else.');
        $this->em->flush();

        $outcome = $this->erase();

        $this->assertOutcome([
            ['task', $assigned->id(), 'erased'],
            ['task', $byGuest->id(), 'erased'],
            ['task_comment', $written->id(), 'erased'],
            ['task_comment', $mentioning->id(), 'erased'],
        ], $outcome->records);
        $task = $this->em->find(Task::class, $assigned->id());
        self::assertNotNull($task);
        self::assertSame('Draft for [erased]', $task->title());
        self::assertSame('Ask [erased], then [erased].', $task->description());
        self::assertSame($this->member->id(), $task->responsible()?->id());
        self::assertSame($this->guest->id(), $this->em->find(Task::class, $byGuest->id())?->responsible()?->id());
        $comment = $this->em->find(TaskComment::class, $written->id());
        self::assertSame('Done, [erased].', $comment?->text());
        self::assertSame($this->member->id(), $comment->author()->id());
        self::assertSame('Thanks, [erased]!', $this->em->find(TaskComment::class, $mentioning->id())?->text());
        self::assertSame('Marek is someone else.', $this->em->find(Task::class, $other->id())?->description());
    }

    public function testErasureReplacesTheMentionsInAProjectForThePersonAndKeepsItsClient(): void
    {
        $forClient = $this->namedProject('Client work', $this->client, $this->owner);
        $forClient->describe('For Jana Nováková, member@example.com.');
        $named = $this->namedProject('Onboarding of Marek Member', null, $this->owner);
        $this->em->flush();

        $outcome = $this->erase();

        self::assertContainsEquals(['project', $forClient->id(), 'erased'], $this->results($outcome->records));
        self::assertContainsEquals(['project', $named->id(), 'erased'], $this->results($outcome->records));
        $project = $this->em->find(Project::class, $forClient->id());
        self::assertSame('Client work', $project?->name());
        self::assertSame('For [erased], [erased].', $project->description());
        self::assertSame($this->client->id(), $project->client()?->id());
        self::assertSame('Onboarding of [erased]', $this->em->find(Project::class, $named->id())?->name());
    }

    public function testErasureDeletesTheRowsThatOnlyLinkThePerson(): void
    {
        $task = $this->task('Other', $this->owner, $this->owner);
        $mentioned = $this->persist(new TaskComment($task, $this->owner, 'See the notes.', false, $this->clock->now()));
        $kept = $this->persist(new CommentMention($mentioned, $this->owner));
        $mention = $this->persist(new CommentMention($mentioned, $this->member));
        $watcher = $this->persist(new TaskWatcher($task, $this->guest));
        $ownWatcher = $this->persist(new TaskWatcher($task, $this->owner));
        $share = $this->persist(WorkShare::of($this->internal, $this->guest, $this->clock->now()));
        $notification = $this->persist(new Notification($this->member, $task, NotificationKind::Assigned, $this->owner, $this->clock->now()));
        $this->em->flush();

        $outcome = $this->erase();

        $this->assertOutcome([
            ['comment_mention', $mention->id(), 'deleted'],
            ['task_watcher', $watcher->id(), 'deleted'],
            ['work_share', $share->id(), 'deleted'],
            ['notification', $notification->id(), 'deleted'],
        ], $outcome->records);
        self::assertNull($this->em->find(CommentMention::class, $mention->id()));
        self::assertNull($this->em->find(TaskWatcher::class, $watcher->id()));
        self::assertNull($this->em->find(WorkShare::class, $share->id()));
        self::assertNull($this->em->find(Notification::class, $notification->id()));
        self::assertNotNull($this->em->find(CommentMention::class, $kept->id()));
        self::assertNotNull($this->em->find(TaskWatcher::class, $ownWatcher->id()));
        self::assertNotNull($this->em->find(Task::class, $task->id()));
    }

    public function testErasureKeepsARecurringTaskAndTakesThePersonOffItsWatchers(): void
    {
        $responsible = $this->recurring('Weekly', $this->owner, responsible: $this->member);
        $watched = $this->recurring('Daily', $this->owner, watchers: [$this->owner->id(), $this->guest->id()]);
        $watchedFirst = $this->recurring('Hourly', $this->owner, watchers: [$this->guest->id(), $this->owner->id()]);
        $field = $this->recurring('Plan', $this->owner, subtasks: ['Send it to marek member'], customFields: ['note' => 'Ask Jana Nováková first', 'size' => 3]);
        $this->em->flush();

        $outcome = $this->erase();

        $this->assertOutcome([
            ['recurring_task', $responsible->id(), 'erased'],
            ['recurring_task', $watched->id(), 'erased'],
            ['recurring_task', $watchedFirst->id(), 'erased'],
            ['recurring_task', $field->id(), 'erased'],
        ], $outcome->records);
        self::assertSame($this->member->id(), $this->em->find(RecurringTask::class, $responsible->id())?->responsible()?->id());
        self::assertSame([$this->owner->id()], $this->em->find(RecurringTask::class, $watched->id())?->watcherIds());
        self::assertSame([$this->owner->id()], $this->em->find(RecurringTask::class, $watchedFirst->id())?->watcherIds(), 'The watchers left stay a list.');
        $planned = $this->em->find(RecurringTask::class, $field->id());
        self::assertSame(['note' => 'Ask [erased] first', 'size' => 3], $planned?->customFields());
        self::assertSame(['Send it to [erased]'], $planned->template()->subtasks);
    }

    public function testErasureLeavesTheFilesOfTheWorkOfThePerson(): void
    {
        $task = $this->task('Draft', $this->member);
        $brief = $this->attach('task', $task->id(), 'brief.txt', 'The brief');
        $this->em->flush();
        $context = new ErasureContext('request', $this->clock->now());

        $this->source()->erase($this->subject(), $this->source()->find($this->subject()), $context);
        $this->em->flush();
        $this->em->clear();

        self::assertSame([], $context->workAfterwards());
        $kept = $this->em->find(Attachment::class, $brief->id());
        self::assertNotNull($kept);
        self::assertStringEqualsFile(self::getContainer()->get(AttachmentFiles::class)->read($kept->id(), $kept->storageKey(), $kept->sha256()), 'The brief');
    }

    public function testErasureErasesAProjectForThePersonAsAboutThemAndTheRestOnlyForItsMentions(): void
    {
        $forClient = $this->namedProject('Client work', $this->client, $this->owner);
        $own = $this->namedProject('Own work', null, $this->member);
        $assigned = $this->task('Draft', $this->owner, $this->member);
        $byGuest = $this->task('Print', $this->owner, $this->guest);
        $this->em->flush();
        $erased = new \ArrayObject();

        $this->source($this->recording($erased))->erase($this->subject(), $this->source()->find($this->subject()), new ErasureContext('request', $this->clock->now()));

        $expected = [
            ['erase', Project::class, $forClient->id()],
            ['eraseMentions', Project::class, $own->id()],
            ['eraseMentions', Task::class, $assigned->id()],
            ['eraseMentions', Task::class, $byGuest->id()],
        ];
        if (class_exists(ProjectTimeFields::class)) {
            $expected[] = ['erase', ProjectTimeFields::class, $forClient->id()];
        }
        self::assertEqualsCanonicalizing($expected, $this->calls($erased));
    }

    public function testErasureRefusesARecordOfAKindWorkDoesNotHave(): void
    {
        $this->expectException(\LogicException::class);
        $this->expectExceptionMessageIsOrContains('Work has no record of the kind "invoice".');

        $this->source()->erase($this->subject(), new FoundRecords(new FoundRecord('invoice', Id::generate(), FoundBy::User)), new ErasureContext('request', $this->clock->now()));
    }

    public function testErasureOfARecordGoneSinceItWasFoundSaysItIsDeleted(): void
    {
        $gone = Id::generate();
        $task = $this->task('Draft', $this->member);
        $this->em->flush();

        $outcome = $this->source()->erase($this->subject(), new FoundRecords(new FoundRecord('task', $gone, FoundBy::User), new FoundRecord('task', $task->id(), FoundBy::User)), new ErasureContext('request', $this->clock->now()));

        $this->assertOutcome([['task', $gone, 'deleted'], ['task', $task->id(), 'erased']], $outcome->records);
    }

    /**
     * Finds and erases the subject's records, stores the erasure and forgets
     * the entities, so that what follows reads the database.
     */
    private function erase(): ErasureOutcome
    {
        $outcome = $this->source()->erase($this->subject(), $this->source()->find($this->subject()), new ErasureContext('request', $this->clock->now()));
        $this->em->flush();
        $this->em->clear();

        return $outcome;
    }

    /**
     * @param list<array{string, string, string}> $expected
     * @param list<RecordErasure>                 $records
     */
    private function assertOutcome(array $expected, array $records): void
    {
        $actual = $this->results($records);
        sort($expected);
        sort($actual);
        self::assertSame($expected, $actual);
    }

    /**
     * @param list<RecordErasure> $records
     *
     * @return list<array{string, string, string}>
     */
    private function results(array $records): array
    {
        return array_map(static fn (RecordErasure $record): array => [$record->record, $record->id, $record->result->value], $records);
    }

    private function source(?PersonalValues $personal = null): PersonalDataSource
    {
        $container = self::getContainer();

        return new WorkPersonalData($this->em, $container->get(RecordValues::class), $container->get(Attachments::class), $container->get(AttachmentFiles::class), $personal ?? $container->get(PersonalValues::class));
    }

    /**
     * The personal values of the application, noting which way each entity
     * is erased: whole, as about the person, or only for their mentions.
     *
     * @param \ArrayObject<int, array{string, object}> $erased
     */
    private function recording(\ArrayObject $erased): PersonalValues
    {
        return new readonly class(self::getContainer()->get(PersonalValues::class), $erased) implements PersonalValues {
            /**
             * @param \ArrayObject<int, array{string, object}> $erased
             */
            public function __construct(private PersonalValues $personal, private \ArrayObject $erased)
            {
            }

            public function erase(object $entity, DataSubject $subject, array $keep = []): array
            {
                $this->erased->append(['erase', $entity]);

                return $this->personal->erase($entity, $subject, $keep);
            }

            public function eraseMentions(object $entity, DataSubject $subject): bool
            {
                $this->erased->append(['eraseMentions', $entity]);

                return $this->personal->eraseMentions($entity, $subject);
            }
        };
    }

    /**
     * @param \ArrayObject<int, array{string, object}> $erased
     *
     * @return list<array{string, class-string, mixed}> the way, the class and the id of each entity erased
     */
    private function calls(\ArrayObject $erased): array
    {
        return array_map(fn (array $call): array => [$call[0], $call[1]::class, $this->em->getUnitOfWork()->getEntityIdentifier($call[1])['id'] ?? null], array_values($erased->getArrayCopy()));
    }

    private function export(FoundRecords $found): InMemoryPersonalDataExport
    {
        $export = new InMemoryPersonalDataExport();
        $this->source()->export($this->subject(), $found, $export);

        return $export;
    }

    /**
     * The member by their user, and the guest by the contact they represent.
     */
    private function subject(): DataSubject
    {
        return new DataSubject([$this->client->id()], [$this->userOf($this->member)], ['member@example.com'], ['Marek Member', 'Jana Nováková']);
    }

    private function attach(string $kind, string $ownerId, string $name, string $content): Attachment
    {
        $id = Id::generate();
        $source = tempnam(sys_get_temp_dir(), 'attachment');
        self::assertIsString($source);
        file_put_contents($source, $content);
        $key = self::getContainer()->get(AttachmentFiles::class)->store($id, $source);
        $this->stored[] = $key;
        $attachment = new Attachment($id, $kind, $ownerId, $name, 'text/plain', \strlen($content), (string) hash_file('sha256', $source), $key, $this->userOf($this->member), $this->clock->now());
        unlink($source);

        return $this->persist($attachment);
    }

    private function userOf(Membership $membership): string
    {
        return $membership->user()->id();
    }

    private function namedProject(string $name, ?Party $client, Membership $creator): Project
    {
        return $this->persist(new Project($name, $client, WorkflowTemplate::Simple, $this->userOf($creator), $this->clock->now()));
    }

    private function task(string $title, Membership $creator, ?Membership $responsible = null): Task
    {
        $task = $this->persist(new Task($this->internal, $title, $this->status, $this->position++, $this->userOf($creator), $this->clock->now()));
        $task->assign($responsible);

        return $task;
    }

    /**
     * @param list<string>         $watchers
     * @param list<string>         $subtasks
     * @param array<string, mixed> $customFields
     */
    private function recurring(string $title, Membership $owner, ?Membership $responsible = null, array $watchers = [], array $subtasks = [], array $customFields = [], string $description = ''): RecurringTask
    {
        $recurrence = new Recurrence(new \DateTimeImmutable('2026-11-30'), RecurrenceUnit::Week, 1, false, RecurrenceEnd::Never, null, null);
        $template = new RecurringTaskTemplate($title, $description, null, $responsible, Priority::None, false, null, [], $watchers, $customFields, $subtasks, $recurrence);

        return $this->persist(new RecurringTask($this->internal, $template, $this->userOf($owner), $this->clock->now()));
    }

    /**
     * The found records in the order of the given entities, which the ids of
     * a fresh schema do not keep.
     *
     * @param list<FoundRecord>                $found
     * @param list<Project|Task|RecurringTask> $entities
     *
     * @return list<FoundRecord>
     */
    private function sorted(array $found, array $entities): array
    {
        $order = array_flip(array_map(static fn (Project|Task|RecurringTask $entity): string => $entity->id(), $entities));
        usort($found, static fn (FoundRecord $a, FoundRecord $b): int => ($order[$a->id] ?? \PHP_INT_MAX) <=> ($order[$b->id] ?? \PHP_INT_MAX));

        return $found;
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
