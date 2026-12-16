<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Activities\Integration\Privacy;

use Doctrine\ORM\EntityManagerInterface;
use Foresi\Activities\Domain\Activity;
use Foresi\Activities\Domain\ActivityLink;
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

/**
 * The activities about a person: linked to their contact, owned or created by
 * their user, or whose subject, body or outcome mentions them, with the files
 * attached to them.
 *
 * Erasure keeps every activity and replaces the mentions of the person in it.
 * An activity linked to the person's contact is about them: its links to the
 * contact are deleted, and so are its attachments, their files once the
 * erasure is stored. An activity of the person's user is the firm's work and
 * keeps its files.
 */
final readonly class ActivitiesPersonalData implements PersonalDataSource
{
    public const string ACTIVITY = 'activity';

    /** The kind of an activity's link to a contact, as Contacts names it. */
    private const string CONTACT = 'contact';
    private const int BATCH = 500;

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
        $conditions = [];
        if ([] !== $subject->partyIds) {
            $conditions[FoundBy::Contact->value] = ['a.id IN (SELECT IDENTITY(l.activity) FROM '.ActivityLink::class." l WHERE l.kind = '".self::CONTACT."' AND l.targetId IN (:parties))", ['parties' => $subject->partyIds]];
        }
        if ([] !== $subject->userIds) {
            $conditions[FoundBy::User->value] = ['a.ownerUserId IN (:users) OR a.createdBy IN (:users)', ['users' => $subject->userIds]];
        }
        $patterns = Mentions::patterns($subject);
        if ([] !== $patterns) {
            $conditions[FoundBy::Mention->value] = $this->mentions('a', ['subject', 'body', 'outcome'], $patterns);
        }

        $found = [];
        foreach ($conditions as $by => [$condition, $parameters]) {
            foreach ($this->ids('SELECT a.id FROM '.Activity::class.' a WHERE '.$condition, $parameters) as $id) {
                $found[] = new FoundRecord(self::ACTIVITY, $id, FoundBy::from($by));
            }
        }

        return new FoundRecords(...$found);
    }

    public function export(DataSubject $subject, FoundRecords $found, PersonalDataExport $export): void
    {
        $ids = array_map(static fn (FoundRecord $record): string => $record->id, $found->of(self::ACTIVITY));
        foreach (array_chunk($ids, self::BATCH) as $batch) {
            $links = [];
            /** @var list<ActivityLink> $rows */
            $rows = $this->em->createQuery('SELECT l FROM '.ActivityLink::class.' l WHERE IDENTITY(l.activity) IN (:ids) ORDER BY l.kind ASC, l.targetId ASC')
                ->setParameter('ids', $batch)
                ->getResult();
            foreach ($rows as $link) {
                $links[$link->activityId()][] = ['kind' => $link->kind(), 'id' => $link->targetId()];
            }
            foreach ($this->em->getRepository(Activity::class)->findBy(['id' => $batch]) as $activity) {
                $export->record(self::ACTIVITY, $activity->id(), [...$this->values->of($activity), 'links' => $links[$activity->id()] ?? []]);
            }
            foreach ($this->attachments->allOf(Activity::ATTACHMENT_KIND, $batch) as $attachment) {
                try {
                    $path = $this->files->read($attachment->id(), $attachment->storageKey(), $attachment->sha256());
                } catch (AttachmentFileUnreadable) {
                    continue;
                }
                $export->file(self::ACTIVITY, $attachment->id(), $attachment->fileName(), $path);
            }
        }
    }

    public function erase(DataSubject $subject, FoundRecords $found, ErasureContext $context): ErasureOutcome
    {
        $erasures = [];
        $about = [];
        foreach ($found->all() as $record) {
            if (self::ACTIVITY !== $record->record) {
                throw new \LogicException(\sprintf('Activities has no record of the kind "%s".', $record->record));
            }
            $activity = $this->em->find(Activity::class, $record->id);
            if (null === $activity) {
                $erasures[] = RecordErasure::deleted($record->record, $record->id);

                continue;
            }
            if (\in_array($record->by, [FoundBy::Contact, FoundBy::EmailAddress], true)) {
                $this->personal->erase($activity, $subject);
                $about[] = $activity->id();
            } else {
                $this->personal->eraseMentions($activity, $subject);
            }
            $erasures[] = RecordErasure::erased($record->record, $record->id);
        }
        foreach (array_chunk($about, self::BATCH) as $batch) {
            $this->unlink($batch, $subject);
            foreach ($this->attachments->allOf(Activity::ATTACHMENT_KIND, $batch) as $attachment) {
                $this->attachments->remove($attachment);
                $key = $attachment->storageKey();
                $context->afterwards(fn () => $this->files->remove($key));
            }
        }

        return new ErasureOutcome(...$erasures);
    }

    /**
     * Deletes the links of the activities to the person's contacts.
     *
     * @param list<string> $activities
     */
    private function unlink(array $activities, DataSubject $subject): void
    {
        if ([] === $subject->partyIds) {
            return;
        }
        /** @var list<ActivityLink> $links */
        $links = $this->em->createQuery('SELECT l FROM '.ActivityLink::class.' l WHERE IDENTITY(l.activity) IN (:ids) AND l.kind = :kind AND l.targetId IN (:parties)')
            ->setParameter('ids', $activities)
            ->setParameter('kind', self::CONTACT)
            ->setParameter('parties', $subject->partyIds)
            ->getResult();
        foreach ($links as $link) {
            $this->em->remove($link);
        }
    }

    /**
     * @param array<string, mixed> $parameters
     *
     * @return list<string>
     */
    private function ids(string $dql, array $parameters): array
    {
        $query = $this->em->createQuery($dql);
        foreach ($parameters as $name => $value) {
            $query->setParameter($name, $value);
        }

        $ids = [];
        foreach ($query->getSingleColumnResult() as $id) {
            $ids[] = $this->id($id);
        }

        return $ids;
    }

    private function id(mixed $id): string
    {
        return \is_string($id) ? $id : throw new \UnexpectedValueException('An id is a string.');
    }

    /**
     * The condition that one of the fields mentions one of the patterns.
     *
     * @param list<string> $fields
     * @param list<string> $patterns
     *
     * @return array{string, array<string, string>}
     */
    private function mentions(string $alias, array $fields, array $patterns): array
    {
        $conditions = [];
        $parameters = [];
        foreach ($patterns as $index => $pattern) {
            $parameters['mention'.$index] = $pattern;
            foreach ($fields as $field) {
                $conditions[] = "LOWER({$alias}.{$field}) LIKE :mention{$index} ESCAPE '".Mentions::ESCAPE."'";
            }
        }

        return ['('.implode(' OR ', $conditions).')', $parameters];
    }
}
