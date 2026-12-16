<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Timesheet\Integration\Privacy;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\ORM\EntityManagerInterface;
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
use Foresi\Timesheet\Domain\ProjectBudgetChange;
use Foresi\Timesheet\Domain\TimeEntry;

/**
 * The time a person worked and the budget changes they made (ADR 0058). A
 * person's time is found through their memberships, by their user or by the
 * contact a membership points at, and the notes by a mention of the person's
 * names or e-mail addresses. The time fields of a project come with the
 * project from Work.
 *
 * Erasure keeps the time and the budget with the firm, with who worked and who
 * changed it: only the mentions of the person in the notes are replaced.
 */
final readonly class TimesheetPersonalData implements PersonalDataSource
{
    public const string TIME_ENTRY = 'time_entry';
    public const string PROJECT_BUDGET_CHANGE = 'project_budget_change';

    /** The entity of each record kind. */
    private const array ENTITIES = [
        self::TIME_ENTRY => TimeEntry::class,
        self::PROJECT_BUDGET_CHANGE => ProjectBudgetChange::class,
    ];

    public function __construct(
        private EntityManagerInterface $em,
        private RecordValues $values,
        private PersonalValues $personal,
    ) {
    }

    public function find(DataSubject $subject): FoundRecords
    {
        return new FoundRecords(
            ...$this->byMembership(self::TIME_ENTRY, 'time_entry', 'membership_id', $this->memberships($subject)),
            ...$this->linked(self::TIME_ENTRY, 'time_entry', 'created_by', $subject->userIds, FoundBy::User),
            ...$this->linked(self::PROJECT_BUDGET_CHANGE, 'project_budget_change', 'created_by', $subject->userIds, FoundBy::User),
            ...$this->mentioning(self::TIME_ENTRY, 'time_entry', ['note'], $subject),
            ...$this->mentioning(self::PROJECT_BUDGET_CHANGE, 'project_budget_change', ['note'], $subject),
        );
    }

    public function export(DataSubject $subject, FoundRecords $found, PersonalDataExport $export): void
    {
        foreach (self::ENTITIES as $record => $class) {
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
        $erasures = [];
        foreach ($found->all() as $record) {
            $class = self::ENTITIES[$record->record] ?? throw new \LogicException(\sprintf('Timesheet has no record of the kind "%s".', $record->record));
            $entity = $this->em->find($class, $record->id);
            if (null === $entity) {
                $erasures[] = RecordErasure::deleted($record->record, $record->id);

                continue;
            }
            // The time worked is the firm's, whoever is found by it: only the mentions go.
            $this->personal->eraseMentions($entity, $subject);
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
}
