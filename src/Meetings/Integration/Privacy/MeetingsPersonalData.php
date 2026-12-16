<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Meetings\Integration\Privacy;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\ParameterType;
use Doctrine\ORM\EntityManagerInterface;
use Foresi\Meetings\Contract\Field\MeetingExtension;
use Foresi\Meetings\Domain\ActionItem;
use Foresi\Meetings\Domain\Attendee;
use Foresi\Meetings\Domain\Meeting;
use Foresi\Meetings\Domain\MeetingLink;
use Foresi\Meetings\Domain\MeetingSeries;
use Foresi\Meetings\Domain\SeriesMember;
use Foresi\Meetings\Infrastructure\Target\ContactMeetingTarget;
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
 * The meetings and series about a person (ADR 0058). A person of the firm is
 * found through their memberships, by their user or by the contact a
 * membership points at; a person from outside the firm by the contact a
 * meeting links. The minutes, titles and agendas are searched for a mention
 * of the person's names or e-mail addresses. The custom fields other modules
 * add to a found meeting come with it.
 *
 * Erasure keeps the meetings with the firm, with who attended and who made
 * them, and replaces the mentions of the person in their text. A meeting with
 * the person's contact is about them and has its custom fields erased too;
 * its link to the contact is deleted, as is the person's place among the
 * members of a series.
 */
final readonly class MeetingsPersonalData implements PersonalDataSource
{
    public const string MEETING = 'meeting';
    public const string MEETING_LINK = 'meeting_link';
    public const string MEETING_ATTENDEE = 'meeting_attendee';
    public const string MEETING_ACTION_ITEM = 'meeting_action_item';
    public const string MEETING_SERIES = 'meeting_series';
    public const string MEETING_SERIES_MEMBER = 'meeting_series_member';

    /** The rows that only link the person to a meeting or a series, deleted by erasure. */
    private const array LINKS = [self::MEETING_LINK, self::MEETING_SERIES_MEMBER];

    /** The entity of each record kind. */
    private const array ENTITIES = [
        self::MEETING => Meeting::class,
        self::MEETING_LINK => MeetingLink::class,
        self::MEETING_ATTENDEE => Attendee::class,
        self::MEETING_ACTION_ITEM => ActionItem::class,
        self::MEETING_SERIES => MeetingSeries::class,
        self::MEETING_SERIES_MEMBER => SeriesMember::class,
    ];

    public function __construct(
        private EntityManagerInterface $em,
        private RecordValues $values,
        private PersonalValues $personal,
    ) {
    }

    public function find(DataSubject $subject): FoundRecords
    {
        $memberships = $this->memberships($subject);
        $records = new FoundRecords(
            ...$this->linked(self::MEETING, 'meetings_meeting', 'created_by', $subject->userIds, FoundBy::User),
            ...$this->withContacts($subject),
            ...$this->byMembership(self::MEETING_ATTENDEE, 'meetings_attendee', 'membership_id', $memberships),
            ...$this->linked(self::MEETING_ACTION_ITEM, 'meetings_action_item', 'created_by', $subject->userIds, FoundBy::User),
            ...$this->linked(self::MEETING_SERIES, 'meetings_series', 'created_by', $subject->userIds, FoundBy::User),
            ...$this->byMembership(self::MEETING_SERIES_MEMBER, 'meetings_series_member', 'membership_id', $memberships),
            ...$this->mentioning(self::MEETING, 'meetings_meeting', ['title', 'minutes'], $subject),
            ...$this->mentioning(self::MEETING_SERIES, 'meetings_series', ['name', 'agenda_template'], $subject),
        );

        return new FoundRecords(...$records->all(), ...$this->extensions($records->of(self::MEETING)));
    }

    public function export(DataSubject $subject, FoundRecords $found, PersonalDataExport $export): void
    {
        foreach ([...self::ENTITIES, ...$this->extensionClasses()] as $record => $class) {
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
    }

    public function erase(DataSubject $subject, FoundRecords $found, ErasureContext $context): ErasureOutcome
    {
        $extensions = $this->extensionClasses();
        $classes = [...self::ENTITIES, ...$extensions];
        // A meeting, and its custom fields, found by a contact is a meeting with the person.
        $about = [self::MEETING, ...array_keys($extensions)];
        $erasures = [];
        foreach ($found->all() as $record) {
            $class = $classes[$record->record] ?? throw new \LogicException(\sprintf('Meetings has no record of the kind "%s".', $record->record));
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
            $erasures[] = RecordErasure::erased($record->record, $record->id);
        }

        return new ErasureOutcome(...$erasures);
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
     * The meetings with one of the person's contacts, and their links to it.
     *
     * @return list<FoundRecord>
     */
    private function withContacts(DataSubject $subject): array
    {
        /** @var list<array{id: string, meeting_id: string}> $rows */
        $rows = $this->em->getConnection()->fetchAllAssociative(
            'SELECT id, meeting_id FROM meetings_link WHERE kind = ? AND target_id IN (?)',
            [ContactMeetingTarget::KIND, $subject->partyIds],
            [ParameterType::STRING, ArrayParameterType::STRING],
        );

        return [
            ...array_map(static fn (array $row): FoundRecord => new FoundRecord(self::MEETING, $row['meeting_id'], FoundBy::Contact), $rows),
            ...array_map(static fn (array $row): FoundRecord => new FoundRecord(self::MEETING_LINK, $row['id'], FoundBy::Contact), $rows),
        ];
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
     * The rows whose free text mentions one of the person's names or e-mail
     * addresses.
     *
     * @param list<string> $columns
     *
     * @return list<FoundRecord>
     */
    private function mentioning(string $record, string $table, array $columns, DataSubject $subject): array
    {
        $conditions = [];
        $parameters = [];
        foreach ($columns as $column) {
            foreach (Mentions::patterns($subject) as $pattern) {
                $conditions[] = 'LOWER('.$column.") LIKE ? ESCAPE '".Mentions::ESCAPE."'";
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
     * The custom fields other modules add to the found meetings, one record
     * per extension, under the name of its table and the id of the meeting.
     *
     * @param list<FoundRecord> $records
     *
     * @return list<FoundRecord>
     */
    private function extensions(array $records): array
    {
        $by = [];
        foreach ($records as $record) {
            $by[$record->id] = $record->by;
        }
        $found = [];
        foreach ($this->extensionClasses() as $kind => $class) {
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
     * @return array<string, class-string> by the name of the extension's table
     */
    private function extensionClasses(): array
    {
        $classes = [];
        foreach ($this->em->getMetadataFactory()->getAllMetadata() as $metadata) {
            if (is_a($metadata->getName(), MeetingExtension::class, true)) {
                $classes[$metadata->getTableName()] = $metadata->getName();
            }
        }

        return $classes;
    }
}
