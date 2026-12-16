<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Work\Integration\Privacy;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\ORM\EntityManagerInterface;
use Foresi\Attachment\Application\AttachmentFiles;
use Foresi\Attachment\Application\AttachmentFileUnreadable;
use Foresi\Attachment\Application\Attachments;
use Foresi\Privacy\Contract\Mentions;
use Foresi\Privacy\Contract\PersonalValues;
use Foresi\Privacy\Contract\RecordValues;
use Foresi\Shared\Contract\Privacy\DataSubject;
use Foresi\Shared\Contract\Privacy\ErasureContext;
use Foresi\Shared\Contract\Privacy\ErasureOutcome;
use Foresi\Shared\Contract\Privacy\FoundBy;
use Foresi\Shared\Contract\Privacy\FoundRecord;
use Foresi\Shared\Contract\Privacy\FoundRecords;
use Foresi\Shared\Contract\Privacy\PersonalDataExport;
use Foresi\Shared\Contract\Privacy\PersonalDataSource;
use Foresi\Shared\Contract\Privacy\RecordErasure;
use Foresi\Work\Contract\Field\ProjectExtension;
use Foresi\Work\Contract\Field\TaskExtension;
use Foresi\Work\Domain\CommentMention;
use Foresi\Work\Domain\Notification;
use Foresi\Work\Domain\Project;
use Foresi\Work\Domain\RecurringTask;
use Foresi\Work\Domain\Task;
use Foresi\Work\Domain\TaskComment;
use Foresi\Work\Domain\TaskWatcher;
use Foresi\Work\Domain\WorkShare;
use Foresi\Work\Infrastructure\Attachment\TaskAttachmentAccess;

/**
 * The projects, tasks and their talk about a person (ADR 0058). A person is
 * found through their memberships: by their user, or by the contact a
 * membership points at. Projects are found by their client too, and every
 * record of free text by a mention of the person's names or e-mail addresses.
 * The custom fields other modules add to a found task or project come with it,
 * and the files attached to a found task or comment.
 *
 * Erasure keeps the work with the firm: a task, comment or recurring task of
 * the person, and every record that mentions them, keeps its people and has
 * the mentions replaced. A project for the person as its client is about
 * them, and has its custom fields erased too. A row that only links the
 * person to a task, a comment or an item they were shared (a watcher, a
 * mention, a share, their notification) is deleted, and the person stops
 * watching the tasks of a recurring task. The files of tasks and comments
 * are the firm's work and stay.
 */
final readonly class WorkPersonalData implements PersonalDataSource
{
    public const string PROJECT = 'project';
    public const string TASK = 'task';
    public const string TASK_COMMENT = 'task_comment';
    public const string COMMENT_MENTION = 'comment_mention';
    public const string TASK_WATCHER = 'task_watcher';
    public const string WORK_SHARE = 'work_share';
    public const string NOTIFICATION = 'notification';
    public const string RECURRING_TASK = 'recurring_task';

    /** The rows that only link the person to a record, deleted by erasure. */
    private const array LINKS = [self::COMMENT_MENTION, self::TASK_WATCHER, self::WORK_SHARE, self::NOTIFICATION];

    /** The entity of each record kind. */
    private const array ENTITIES = [
        self::PROJECT => Project::class,
        self::TASK => Task::class,
        self::TASK_COMMENT => TaskComment::class,
        self::COMMENT_MENTION => CommentMention::class,
        self::TASK_WATCHER => TaskWatcher::class,
        self::WORK_SHARE => WorkShare::class,
        self::NOTIFICATION => Notification::class,
        self::RECURRING_TASK => RecurringTask::class,
    ];

    public function __construct(
        private EntityManagerInterface $em,
        private RecordValues $values,
        private Attachments $attachments,
        private AttachmentFiles $files,
        private PersonalValues $personal,
    ) {
    }

    public function find(DataSubject $subject): FoundRecords
    {
        $memberships = $this->memberships($subject);
        $records = new FoundRecords(
            ...$this->linked(self::PROJECT, 'project', 'client_id', $subject->partyIds, FoundBy::Contact),
            ...$this->linked(self::PROJECT, 'project', 'created_by', $subject->userIds, FoundBy::User),
            ...$this->byMembership(self::TASK, 'task', 'responsible_id', $memberships),
            ...$this->linked(self::TASK, 'task', 'created_by', $subject->userIds, FoundBy::User),
            ...$this->byMembership(self::TASK_COMMENT, 'task_comment', 'author_id', $memberships),
            ...$this->byMembership(self::COMMENT_MENTION, 'comment_mention', 'membership_id', $memberships),
            ...$this->byMembership(self::TASK_WATCHER, 'task_watcher', 'membership_id', $memberships),
            ...$this->byMembership(self::WORK_SHARE, 'work_share', 'membership_id', $memberships),
            ...$this->byMembership(self::NOTIFICATION, 'notification', 'recipient_id', $memberships),
            ...$this->byMembership(self::RECURRING_TASK, 'recurring_task', 'responsible_id', $memberships),
            ...$this->linked(self::RECURRING_TASK, 'recurring_task', 'owner_id', $subject->userIds, FoundBy::User),
            ...$this->watching($memberships),
            ...$this->mentioning(self::PROJECT, 'project', ['name', 'description'], [], $subject),
            ...$this->mentioning(self::TASK, 'task', ['title', 'description'], [], $subject),
            ...$this->mentioning(self::TASK_COMMENT, 'task_comment', ['body'], [], $subject),
            ...$this->mentioning(self::RECURRING_TASK, 'recurring_task', ['title', 'description'], ['custom_fields', 'subtasks'], $subject),
        );

        return new FoundRecords(
            ...$records->all(),
            ...$this->extensions($records->of(self::TASK), TaskExtension::class),
            ...$this->extensions($records->of(self::PROJECT), ProjectExtension::class),
        );
    }

    public function export(DataSubject $subject, FoundRecords $found, PersonalDataExport $export): void
    {
        $classes = [...self::ENTITIES, ...$this->extensionClasses(TaskExtension::class), ...$this->extensionClasses(ProjectExtension::class)];
        foreach ($classes as $record => $class) {
            $ids = array_map(static fn (FoundRecord $found): string => $found->id, $found->of($record));
            // One query loads them all; each is then read from the identity map.
            $this->em->getRepository($class)->findBy([$this->em->getClassMetadata($class)->getSingleIdentifierFieldName() => $ids]);
            foreach ($ids as $id) {
                $entity = $this->em->find($class, $id);
                if (null !== $entity) {
                    $export->record($record, $id, $this->values->of($entity));
                }
            }
        }
        $this->attached(self::TASK, TaskAttachmentAccess::KIND, $found, $export);
        $this->attached(self::TASK_COMMENT, TaskAttachmentAccess::COMMENT_KIND, $found, $export);
    }

    public function erase(DataSubject $subject, FoundRecords $found, ErasureContext $context): ErasureOutcome
    {
        $projectExtensions = $this->extensionClasses(ProjectExtension::class);
        $classes = [...self::ENTITIES, ...$this->extensionClasses(TaskExtension::class), ...$projectExtensions];
        // Only a project, and its custom fields, is about the person when it is found by a contact: its client.
        $about = [self::PROJECT, ...array_keys($projectExtensions)];
        $memberships = array_keys($this->memberships($subject));
        $erasures = [];
        foreach ($found->all() as $record) {
            $class = $classes[$record->record] ?? throw new \LogicException(\sprintf('Work has no record of the kind "%s".', $record->record));
            $entity = $this->em->find($class, $record->id);
            if (null === $entity) {
                $erasures[] = RecordErasure::deleted($record->record, $record->id);

                continue;
            }
            if (\in_array($record->record, self::LINKS, true)) {
                $this->em->remove($entity);
                $erasures[] = RecordErasure::deleted($record->record, $record->id);

                continue;
            }
            if (\in_array($record->record, $about, true) && \in_array($record->by, [FoundBy::Contact, FoundBy::EmailAddress], true)) {
                $this->personal->erase($entity, $subject);
            } else {
                $this->personal->eraseMentions($entity, $subject);
            }
            if ($entity instanceof RecurringTask) {
                $entity->stopWatching($memberships);
            }
            $erasures[] = RecordErasure::erased($record->record, $record->id);
        }

        return new ErasureOutcome(...$erasures);
    }

    /**
     * The files attached to the found records of a kind, deleted ones included,
     * except a file that is gone or changed.
     */
    private function attached(string $record, string $ownerKind, FoundRecords $found, PersonalDataExport $export): void
    {
        $ids = array_map(static fn (FoundRecord $found): string => $found->id, $found->of($record));
        foreach ($this->attachments->allOf($ownerKind, $ids) as $attachment) {
            try {
                $path = $this->files->read($attachment->id(), $attachment->storageKey(), $attachment->sha256());
            } catch (AttachmentFileUnreadable) {
                continue;
            }
            $export->file($record, $attachment->id(), $attachment->fileName(), $path);
        }
    }

    /**
     * The memberships that are the person: of one of their users, or pointing
     * at one of their contacts.
     *
     * @return array<string, FoundBy> by membership id
     */
    private function memberships(DataSubject $subject): array
    {
        /** @var list<array{id: string, user_id: string}> $rows */
        $rows = $this->em->getConnection()->fetchAllAssociative(
            'SELECT id, user_id FROM membership WHERE user_id IN (?) OR party_id IN (?)',
            [$subject->userIds, $subject->partyIds],
            [ArrayParameterType::STRING, ArrayParameterType::STRING],
        );
        $memberships = [];
        foreach ($rows as $row) {
            $memberships[$row['id']] = \in_array($row['user_id'], $subject->userIds, true) ? FoundBy::User : FoundBy::Contact;
        }

        return $memberships;
    }

    /**
     * The rows linking one of the memberships, found as the membership was.
     *
     * @param array<string, FoundBy> $memberships
     *
     * @return list<FoundRecord>
     */
    private function byMembership(string $record, string $table, string $column, array $memberships): array
    {
        /** @var list<array{id: string, membership_id: string}> $rows */
        $rows = $this->em->getConnection()->fetchAllAssociative(
            \sprintf('SELECT id, %s AS membership_id FROM %s WHERE %1$s IN (?)', $column, $table),
            [array_keys($memberships)],
            [ArrayParameterType::STRING],
        );

        return array_map(static fn (array $row): FoundRecord => new FoundRecord($record, $row['id'], $memberships[$row['membership_id']]), $rows);
    }

    /**
     * The rows whose column holds one of the ids.
     *
     * @param list<string> $ids
     *
     * @return list<FoundRecord>
     */
    private function linked(string $record, string $table, string $column, array $ids, FoundBy $by): array
    {
        /** @var list<string> $found */
        $found = $this->em->getConnection()->fetchFirstColumn(
            \sprintf('SELECT id FROM %s WHERE %s IN (?)', $table, $column),
            [$ids],
            [ArrayParameterType::STRING],
        );

        return array_map(static fn (string $id): FoundRecord => new FoundRecord($record, $id, $by), $found);
    }

    /**
     * The recurring tasks that make the person a watcher of their tasks, by
     * the membership ids of their JSON list.
     *
     * @param array<string, FoundBy> $memberships
     *
     * @return list<FoundRecord>
     */
    private function watching(array $memberships): array
    {
        $found = [];
        foreach ($memberships as $membership => $by) {
            /** @var list<string> $ids */
            $ids = $this->em->getConnection()->fetchFirstColumn('SELECT id FROM recurring_task WHERE CAST(watcher_ids AS TEXT) LIKE ?', ['%"'.$membership.'"%']);
            foreach ($ids as $id) {
                $found[] = new FoundRecord(self::RECURRING_TASK, $id, $by);
            }
        }

        return $found;
    }

    /**
     * The rows whose free text mentions one of the person's names or e-mail
     * addresses; a JSON column is searched as its text, where a letter outside
     * ASCII is written as an escape.
     *
     * @param list<string> $columns     of text
     * @param list<string> $jsonColumns of JSON
     *
     * @return list<FoundRecord>
     */
    private function mentioning(string $record, string $table, array $columns, array $jsonColumns, DataSubject $subject): array
    {
        $conditions = [];
        $parameters = [];
        foreach ($columns as $column) {
            foreach (Mentions::patterns($subject) as $pattern) {
                $conditions[] = 'LOWER('.$column.") LIKE ? ESCAPE '".Mentions::ESCAPE."'";
                $parameters[] = $pattern;
            }
        }
        foreach ($jsonColumns as $column) {
            foreach ($this->jsonPatterns($subject) as $pattern) {
                $conditions[] = 'LOWER(CAST('.$column." AS TEXT)) LIKE ? ESCAPE '".Mentions::ESCAPE."'";
                $parameters[] = $pattern;
            }
        }
        if ([] === $conditions) {
            return [];
        }
        /** @var list<string> $ids */
        $ids = $this->em->getConnection()->fetchFirstColumn('SELECT id FROM '.$table.' WHERE '.implode(' OR ', $conditions), $parameters);

        return array_map(static fn (string $id): FoundRecord => new FoundRecord($record, $id, FoundBy::Mention), $ids);
    }

    /**
     * The patterns of a mention in JSON text: as written, and with the letters
     * outside ASCII escaped as JSON writes them.
     *
     * @return list<string>
     */
    private function jsonPatterns(DataSubject $subject): array
    {
        $patterns = Mentions::patterns($subject);
        foreach ([...$subject->names, ...$subject->emailAddresses] as $term) {
            $patterns[] = '%'.addcslashes(trim(json_encode(mb_strtolower($term), \JSON_THROW_ON_ERROR), '"'), Mentions::ESCAPE.'%_').'%';
        }

        return $patterns;
    }

    /**
     * The custom fields other modules add to the found records, one record per
     * extension, under the name of its table and the id of the record.
     *
     * @param list<FoundRecord>                                          $records
     * @param class-string<TaskExtension>|class-string<ProjectExtension> $extension
     *
     * @return list<FoundRecord>
     */
    private function extensions(array $records, string $extension): array
    {
        $by = [];
        foreach ($records as $record) {
            $by[$record->id] = $record->by;
        }
        $found = [];
        foreach ($this->extensionClasses($extension) as $kind => $class) {
            $metadata = $this->em->getClassMetadata($class);
            /** @var list<string> $ids */
            $ids = $this->em->getConnection()->fetchFirstColumn(
                \sprintf('SELECT %s FROM %s WHERE %1$s IN (?)', $metadata->getSingleIdentifierColumnName(), $metadata->getTableName()),
                [array_keys($by)],
                [ArrayParameterType::STRING],
            );
            foreach ($ids as $id) {
                $found[] = new FoundRecord($kind, $id, $by[$id]);
            }
        }

        return $found;
    }

    /**
     * @param class-string $extension
     *
     * @return array<string, class-string> by the name of the extension's table
     */
    private function extensionClasses(string $extension): array
    {
        $classes = [];
        foreach ($this->em->getMetadataFactory()->getAllMetadata() as $metadata) {
            if (is_a($metadata->getName(), $extension, true)) {
                $classes[$metadata->getTableName()] = $metadata->getName();
            }
        }

        return $classes;
    }
}
