<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Timesheet\Infrastructure\Doctrine;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Query;
use Foresi\Audit\Application\AuditActor;
use Foresi\Identity\Application\OwnerCheck;
use Foresi\Identity\Application\People;
use Foresi\Identity\Application\UserNames;
use Foresi\Identity\Application\UserRepository;
use Foresi\Identity\Domain\Membership;
use Foresi\Instance\Application\InstanceClock;
use Foresi\Shared\Application\View\Condition;
use Foresi\Shared\Application\View\FieldType;
use Foresi\Shared\Application\View\ViewFilter;
use Foresi\Shared\Domain\Id;
use Foresi\Shared\Infrastructure\View\DqlConditions;
use Foresi\Timesheet\Application\ProjectTimeSettings;
use Foresi\Timesheet\Application\TaskTime;
use Foresi\Timesheet\Application\TimeDay;
use Foresi\Timesheet\Application\TimeEntries;
use Foresi\Timesheet\Application\TimeEntryRow;
use Foresi\Timesheet\Application\TimeEntrySliceFilter;
use Foresi\Timesheet\Application\TimeGrouping;
use Foresi\Timesheet\Application\TimeQueries;
use Foresi\Timesheet\Application\TimeReport;
use Foresi\Timesheet\Application\TimeReportFilter;
use Foresi\Timesheet\Application\TimeTarget;
use Foresi\Timesheet\Application\TimeTotal;
use Foresi\Timesheet\Application\TimeWeek;
use Foresi\Timesheet\Application\TrashedTime;
use Foresi\Timesheet\Application\View\TimeReportLists;
use Foresi\Timesheet\Domain\TimeEntry;
use Foresi\Timesheet\Infrastructure\InvoiceNumbers;
use Foresi\Work\Contract\ProjectRef;
use Foresi\Work\Contract\RecordedWork;
use Foresi\Work\Contract\SeenDql;
use Foresi\Work\Contract\TaskRef;

/**
 * The read side of time in DQL. A query keeps to the scope of WorkVisibility
 * through Work's SeenDql, so a report over a year reads only what the person sees and adds it up in the database; a single entry is
 * checked in PHP through Work's RecordedWork, the rule commands use too. Time in the
 * trash, and time on a task in the trash, is left out everywhere but the trash. The lines of a task and of a week name
 * the invoice that billed them.
 */
final readonly class DoctrineTimeQueries implements TimeQueries
{
    private const string ENTRIES = 'SELECT e, p, c, t, m, u FROM '.TimeEntry::class.' e JOIN e.project p LEFT JOIN p.client c LEFT JOIN e.task t JOIN e.membership m JOIN m.user u';
    private const string FROM = ' FROM '.TimeEntry::class.' e JOIN e.project p LEFT JOIN p.client c LEFT JOIN e.task t JOIN e.membership m JOIN m.user u';
    private const string NOT_TRASHED = ' AND e.deletedAt IS NULL AND (t.id IS NULL OR t.deletedAt IS NULL)';
    public const int PAGE_SIZE = 100;
    private const int BATCH = 200;
    /** The columns of the fields of TimeReportLists; invoiced is a link to an invoice line, compiled as a boolean. */
    private const array REPORT_COLUMNS = [
        TimeReportLists::WORKED_ON => 'e.workedOn',
        TimeReportLists::PROJECT => 'p.id',
        TimeReportLists::CLIENT => 'c.id',
        TimeReportLists::PERSON => 'm.id',
        TimeReportLists::BILLABLE => 'e.billable',
    ];
    /** What a reference that is no id at all matches: nothing, as one no longer there (spec D4). */
    private const string NO_ID = '00000000-0000-0000-0000-000000000000';

    public function __construct(
        private ProjectTimeSettings $settings,
        private EntityManagerInterface $entityManager,
        private RecordedWork $visibility,
        private TimeEntries $entries,
        private People $people,
        private AuditActor $actor,
        private OwnerCheck $owner,
        private UserNames $names,
        private InvoiceNumbers $invoices,
        private UserRepository $users,
        private InstanceClock $clock,
    ) {
    }

    public function ofTask(string $taskId): ?TaskTime
    {
        $task = $this->entityManager->getRepository(TaskRef::class)->findOneBy(['id' => $taskId, 'deletedAt' => null]);
        if (!$task instanceof TaskRef || !$this->visibility->canSeeTask($task)) {
            return null;
        }
        // The task is seen, and its time with it.
        /** @var list<TimeEntry> $entries */
        $entries = $this->entityManager
            ->createQuery(self::ENTRIES.' WHERE e.task = :task AND e.deletedAt IS NULL ORDER BY e.workedOn DESC, e.createdAt DESC, e.id DESC')
            ->setParameter('task', $task->id())
            ->getResult();
        $me = $this->me();
        $owner = $this->owner->isOwner();
        $numbers = $this->invoiceNumbers($entries);
        $rows = array_map(fn (TimeEntry $entry): TimeEntryRow => $this->row($entry, $me?->id(), $owner, $numbers), $entries);

        return new TaskTime($task->id(), $rows, $this->total($rows), $task->estimateMinutes());
    }

    public function week(\DateTimeImmutable $day, ?string $membershipId = null, string $text = ''): ?TimeWeek
    {
        $me = $this->me();
        $person = null === $membershipId || $membershipId === $me?->id() ? $me : $this->people->membership($membershipId);
        if (!$person instanceof Membership || ($person->id() !== $me?->id() && !$this->owner->isOwner())) {
            return null;
        }
        $monday = $day->setISODate((int) $day->format('o'), (int) $day->format('W'))->setTime(0, 0);
        $seen = $this->visibility->seenRecorded('p', 't');
        $text = trim(mb_substr($text, 0, 100));
        $found = '' === $text ? '' : " AND (LOWER(e.note) LIKE :text ESCAPE '!' OR LOWER(t.title) LIKE :text ESCAPE '!' OR LOWER(p.name) LIKE :text ESCAPE '!' OR LOWER(c.displayName) LIKE :text ESCAPE '!')";
        $query = $this->seen($seen, $this->entityManager
            ->createQuery(self::ENTRIES.$seen->joins.' WHERE e.membership = :membership AND e.workedOn >= :from AND e.workedOn < :until'.self::NOT_TRASHED.$found.$seen->where.' ORDER BY e.workedOn ASC, e.createdAt ASC, e.id ASC'))
            ->setParameter('membership', $person->id())
            ->setParameter('from', $monday, Types::DATE_IMMUTABLE)
            ->setParameter('until', $monday->modify('+7 days'), Types::DATE_IMMUTABLE);
        if ('' !== $text) {
            $query->setParameter('text', '%'.str_replace(['!', '%', '_'], ['!!', '!%', '!_'], mb_strtolower($text)).'%');
        }
        /** @var list<TimeEntry> $entries */
        $entries = $query->getResult();
        $owner = $this->owner->isOwner();
        $numbers = $this->invoiceNumbers($entries);
        $byDay = [];
        foreach ($entries as $entry) {
            $byDay[$entry->workedOn()->format('Y-m-d')][] = $this->row($entry, $me?->id(), $owner, $numbers);
        }
        $days = [];
        for ($i = 0; $i < 7; ++$i) {
            $date = $monday->modify(sprintf('+%d days', $i));
            $rows = $byDay[$date->format('Y-m-d')] ?? [];
            $days[] = new TimeDay($date, $rows, $this->total($rows));
        }

        return new TimeWeek($person->id(), $monday, $days, array_sum(array_map(static fn (TimeDay $day): int => $day->totalMinutes, $days)));
    }

    public function running(): ?TimeEntryRow
    {
        $me = $this->me();
        if (!$me instanceof Membership) {
            return null;
        }
        $entry = $this->entries->running($me);

        return $entry instanceof TimeEntry ? $this->row($entry, $me->id(), $this->owner->isOwner()) : null;
    }

    public function taskTarget(string $taskId): ?TimeTarget
    {
        $task = $this->entityManager->getRepository(TaskRef::class)->findOneBy(['id' => $taskId, 'deletedAt' => null]);
        if (!$task instanceof TaskRef || !$this->me() instanceof Membership) {
            return null;
        }
        $project = $task->project();

        return $project->isArchived() || !$this->visibility->canRecordWork($project, $task)
            ? null
            : new TimeTarget($project->id(), $project->name(), $task->id(), $task->title(), $this->settings->billsByDefault($project));
    }

    public function projectTarget(string $projectId): ?TimeTarget
    {
        $project = $this->entityManager->getRepository(ProjectRef::class)->findOneBy(['id' => $projectId]);
        if (!$project instanceof ProjectRef || !$this->me() instanceof Membership) {
            return null;
        }

        return $project->isArchived() || !$this->visibility->canRecordWork($project, null)
            ? null
            : new TimeTarget($project->id(), $project->name(), null, null, $this->settings->billsByDefault($project));
    }

    public function taskTargets(string $projectId): array
    {
        $project = $this->entityManager->getRepository(ProjectRef::class)->findOneBy(['id' => $projectId]);
        if (!$project instanceof ProjectRef || $project->isArchived() || !$this->me() instanceof Membership || !$this->visibility->canManage()) {
            return [];
        }
        $seen = $this->visibility->seenTasks('t');
        /** @var list<TaskRef> $tasks */
        $tasks = $this->seen($seen, $this->entityManager
            ->createQuery('SELECT t FROM '.TaskRef::class.' t'.$seen->joins.' WHERE t.project = :project AND t.deletedAt IS NULL'.$seen->where.' ORDER BY t.title ASC, t.id ASC'))
            ->setParameter('project', $project->id())
            ->getResult();

        return array_map(fn (TaskRef $task): TimeTarget => new TimeTarget($project->id(), $project->name(), $task->id(), $task->title(), $this->settings->billsByDefault($project)), $tasks);
    }

    public function report(TimeReportFilter $filter, TimeGrouping $grouping, int $page = 1): TimeReport
    {
        [$where, $parameters, $seen] = $this->reportWhere($filter);
        $billable = 'SUM(CASE WHEN e.billable = :yes THEN e.minutes ELSE 0 END)';
        [$select, $group] = match ($grouping) {
            TimeGrouping::Project => ['p.id AS id, p.name AS label', 'p.id, p.name'],
            TimeGrouping::Person => ['m.id AS id, u.displayName AS label, u.erasedAt AS erased', 'm.id, u.displayName, u.erasedAt'],
            TimeGrouping::Task => ['p.id AS id, t.title AS label, p.name AS detail, t.id AS task', 'p.id, p.name, t.id, t.title'],
        };
        /** @var list<array{id: string, label: ?string, erased?: mixed, detail?: string, task?: ?string, minutes: int|string|null, billable: int|string|null, entries: int|string}> $lines */
        $lines = $this->bind($this->seen($seen, $this->entityManager
            ->createQuery('SELECT '.$select.', SUM(e.minutes) AS minutes, '.$billable.' AS billable, COUNT(e.id) AS entries'.self::FROM.$seen->joins.' WHERE '.$where.' GROUP BY '.$group)), $parameters)
            ->setParameter('yes', true, Types::BOOLEAN)
            ->getArrayResult();
        $totals = array_map(fn (array $line): TimeTotal => new TimeTotal(
            $line['id'].(TimeGrouping::Task === $grouping ? '/'.($line['task'] ?? '') : ''),
            match (true) {
                TimeGrouping::Task === $grouping && null === ($line['task'] ?? null) => null,
                null !== ($line['erased'] ?? null) => $this->names->formerUser(),
                default => (string) $line['label'],
            },
            $line['detail'] ?? null,
            (int) $line['minutes'],
            (int) $line['billable'],
            (int) $line['entries'],
        ), $lines);
        usort($totals, static fn (TimeTotal $a, TimeTotal $b): int => [$b->minutes, $a->detail ?? '', $a->label ?? ''] <=> [$a->minutes, $b->detail ?? '', $b->label ?? '']);
        $count = array_sum(array_map(static fn (TimeTotal $total): int => $total->entries, $totals));
        $pages = max(1, (int) ceil($count / self::PAGE_SIZE));
        $page = max(1, min($page, $pages));
        $me = $this->me();
        $owner = $this->owner->isOwner();
        /** @var list<TimeEntry> $entries */
        $entries = $this->bind($this->seen($seen, $this->entityManager
            ->createQuery(self::ENTRIES.$seen->joins.' WHERE '.$where.' ORDER BY e.workedOn DESC, e.createdAt DESC, e.id DESC')), $parameters)
            ->setFirstResult(($page - 1) * self::PAGE_SIZE)
            ->setMaxResults(self::PAGE_SIZE)
            ->getResult();

        return new TimeReport(
            $totals,
            array_sum(array_map(static fn (TimeTotal $total): int => $total->minutes, $totals)),
            array_sum(array_map(static fn (TimeTotal $total): int => $total->billableMinutes, $totals)),
            $count,
            array_map(fn (TimeEntry $entry): TimeEntryRow => $this->row($entry, $me?->id(), $owner), $entries),
            $page,
            $pages,
        );
    }

    public function reportEntries(TimeReportFilter $filter): iterable
    {
        [$where, $parameters, $seen] = $this->reportWhere($filter);
        $me = $this->me()?->id();
        $owner = $this->owner->isOwner();
        // Keyset batches: a page of a long report never shifts under the one before it.
        $after = null;
        do {
            $query = $this->bind($this->seen($seen, $this->entityManager
                ->createQuery(self::ENTRIES.$seen->joins.' WHERE '.$where.(null === $after ? '' : ' AND (e.workedOn > :after_day OR (e.workedOn = :after_day AND e.id > :after_id))').' ORDER BY e.workedOn ASC, e.id ASC')), $parameters)
                ->setMaxResults(self::BATCH);
            if (null !== $after) {
                $query->setParameter('after_day', $after->workedOn(), Types::DATE_IMMUTABLE)->setParameter('after_id', $after->id());
            }
            /** @var list<TimeEntry> $entries */
            $entries = $query->getResult();
            foreach ($entries as $entry) {
                yield $this->row($entry, $me, $owner);
            }
            $after = [] === $entries ? null : $entries[array_key_last($entries)];
        } while (self::BATCH === \count($entries));
    }

    public function runningEntries(TimeReportFilter $filter): array
    {
        [$where, $parameters, $seen] = $this->reportWhere($filter, true);
        $me = $this->me()?->id();
        $owner = $this->owner->isOwner();
        /** @var list<TimeEntry> $entries */
        $entries = $this->bind($this->seen($seen, $this->entityManager
            ->createQuery(self::ENTRIES.$seen->joins.' WHERE '.$where.' ORDER BY e.workedOn ASC, e.id ASC')), $parameters)
            ->getResult();

        return array_map(fn (TimeEntry $entry): TimeEntryRow => $this->row($entry, $me, $owner), $entries);
    }

    /**
     * The condition of a report, its values and the scope of the person; of
     * the timers that still run instead of the time logged when $running.
     *
     * @return array{string, array<string, array{mixed, string|ArrayParameterType|null}>, SeenDql}
     */
    private function reportWhere(TimeReportFilter $filter, bool $running = false): array
    {
        $where = 'e.minutes IS '.($running ? '' : 'NOT ').'NULL'.self::NOT_TRASHED;
        $parameters = [];
        if ($filter->from instanceof \DateTimeImmutable) {
            $where .= ' AND e.workedOn >= :from';
            $parameters['from'] = [$filter->from, Types::DATE_IMMUTABLE];
        }
        if ($filter->until instanceof \DateTimeImmutable) {
            $where .= ' AND e.workedOn <= :until';
            $parameters['until'] = [$filter->until, Types::DATE_IMMUTABLE];
        }
        if (null !== $filter->projectId) {
            $where .= ' AND p.id = :project';
            $parameters['project'] = [$filter->projectId, Types::GUID];
        }
        if (null !== $filter->clientId) {
            $where .= ' AND c.id = :client';
            $parameters['client'] = [$filter->clientId, Types::GUID];
        }
        if (null !== $filter->membershipId) {
            $where .= ' AND m.id = :membership';
            $parameters['membership'] = [$filter->membershipId, Types::GUID];
        }
        if (null !== $filter->billable) {
            $where .= ' AND e.billable = :billable';
            $parameters['billable'] = [$filter->billable, Types::BOOLEAN];
        }
        if (null !== $filter->invoiced) {
            $where .= ' AND e.invoiceLineId IS '.($filter->invoiced ? 'NOT ' : '').'NULL';
        }
        $text = trim(mb_substr($filter->text, 0, 100));
        if ('' !== $text) {
            $where .= " AND (LOWER(e.note) LIKE :text ESCAPE '!' OR LOWER(t.title) LIKE :text ESCAPE '!' OR LOWER(p.name) LIKE :text ESCAPE '!' OR LOWER(c.displayName) LIKE :text ESCAPE '!')";
            $parameters['text'] = ['%'.str_replace(['!', '%', '_'], ['!!', '!%', '!_'], mb_strtolower($text)).'%', null];
        }
        if ([] !== $filter->conditions->conditions) {
            $derived = static fn (Condition $condition): array => [match ($condition->field) {
                TimeReportLists::INVOICED => DqlConditions::derivedBoolean($condition, 'e.invoiceLineId IS NOT NULL'),
                default => throw new \LogicException(\sprintf('The field "%s" of the time report has no SQL.', $condition->field)),
            }, []];
            [$condition, $bound] = new DqlConditions(TimeReportLists::list(), self::REPORT_COLUMNS, $derived(...))->compile($this->ids($filter->conditions), $this->clock->today(...), 'v');
            $where .= ' AND '.$condition;
            $parameters += $bound;
        }
        // Guests never see time; nor does anyone without a membership.
        $seen = $this->visibility->canManage() ? $this->visibility->seenRecorded('p', 't') : SeenDql::nothing();

        return [$where.$seen->where, $parameters, $seen];
    }

    /**
     * The conditions with every reference that is no id made one that matches nothing:
     * an id column compares only with an id.
     */
    private function ids(ViewFilter $filter): ViewFilter
    {
        $list = TimeReportLists::list();
        $id = static fn (mixed $value): mixed => \is_string($value) && 1 !== preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i', $value) ? self::NO_ID : $value;

        return new ViewFilter(array_map(static fn (Condition $condition): Condition => FieldType::Reference === ($list->fields[$condition->field] ?? null)?->type
            ? new Condition($condition->field, $condition->op, \is_array($condition->value) ? array_map($id, $condition->value) : $id($condition->value))
            : $condition, $filter->conditions));
    }

    /**
     * Binds the parameters of what the person sees; Doctrine infers their types.
     *
     * @template TKey
     * @template TResult
     *
     * @param Query<TKey, TResult> $query
     *
     * @return Query<TKey, TResult>
     */
    private function seen(SeenDql $seen, Query $query): Query
    {
        foreach ($seen->parameters as $name => $value) {
            $query->setParameter($name, $value);
        }

        return $query;
    }

    /**
     * @template TKey
     * @template TResult
     *
     * @param Query<TKey, TResult>                                        $query
     * @param array<string, array{mixed, string|ArrayParameterType|null}> $parameters
     *
     * @return Query<TKey, TResult>
     */
    private function bind(Query $query, array $parameters): Query
    {
        foreach ($parameters as $name => [$value, $type]) {
            $query->setParameter($name, $value, $type);
        }

        return $query;
    }

    public function slice(TimeEntrySliceFilter $filter, ?string $afterId, int $limit): array
    {
        $me = $this->me();
        // Guests never see time; nor does anyone without a membership.
        if (!$me instanceof Membership || !$this->visibility->canManage()) {
            return [];
        }
        $where = 'e.deletedAt IS NULL AND (t.id IS NULL OR t.deletedAt IS NULL)';
        $parameters = [];
        foreach (['project' => [$filter->projectId, 'p.id'], 'task' => [$filter->taskId, 't.id']] as $name => [$id, $column]) {
            if (null === $id) {
                continue;
            }
            if (!Id::isValid($id)) {
                return [];
            }
            $where .= ' AND '.$column.' = :'.$name;
            $parameters[$name] = [$id, Types::GUID];
        }
        $person = TimeEntrySliceFilter::ME === $filter->person ? $me->id() : $filter->person;
        if (null !== $person) {
            if (!Id::isValid($person)) {
                return [];
            }
            $where .= ' AND m.id = :membership';
            $parameters['membership'] = [$person, Types::GUID];
        }
        if ($filter->from instanceof \DateTimeImmutable) {
            $where .= ' AND e.workedOn >= :from';
            $parameters['from'] = [$filter->from, Types::DATE_IMMUTABLE];
        }
        if ($filter->until instanceof \DateTimeImmutable) {
            $where .= ' AND e.workedOn <= :until';
            $parameters['until'] = [$filter->until, Types::DATE_IMMUTABLE];
        }
        if (null !== $afterId) {
            $where .= ' AND e.id < :after';
            $parameters['after'] = [$afterId, Types::GUID];
        }
        $seen = $this->visibility->seenRecorded('p', 't');
        /** @var list<TimeEntry> $entries */
        $entries = $this->bind($this->seen($seen, $this->entityManager->createQuery(self::ENTRIES.$seen->joins.' WHERE '.$where.$seen->where.' ORDER BY e.id DESC')), $parameters)
            ->setMaxResults($limit)
            ->getResult();
        $numbers = $this->invoiceNumbers($entries);
        $owner = $this->owner->isOwner();

        return array_map(fn (TimeEntry $entry): TimeEntryRow => $this->row($entry, $me->id(), $owner, $numbers), $entries);
    }

    public function entry(string $entryId): ?TimeEntryRow
    {
        $me = $this->me();
        $entry = $this->entries->entry($entryId);
        if (!$me instanceof Membership || !$entry instanceof TimeEntry || !$this->visibility->canManage()) {
            return null;
        }

        return $this->rows([$entry], $me)[0] ?? null;
    }

    public function editable(string $entryId): ?TimeEntryRow
    {
        $me = $this->me();
        $entry = $this->entries->entry($entryId);
        if (!$me instanceof Membership || !$entry instanceof TimeEntry) {
            return null;
        }
        $rows = $this->rows([$entry], $me);

        return [] !== $rows && $rows[0]->editable ? $rows[0] : null;
    }

    public function trash(string $projectId): array
    {
        /** @var list<TimeEntry> $entries */
        $entries = $this->trashed($projectId, 'SELECT e, t, m, u', ' ORDER BY e.deletedAt DESC, e.id DESC')?->getResult() ?? [];
        $names = $this->users->namesOf(array_values(array_unique(array_filter(array_map(static fn (TimeEntry $entry): ?string => $entry->deletedBy(), $entries), \is_string(...)))));
        $me = $this->me()?->id();
        $owner = $this->owner->isOwner();

        return array_map(fn (TimeEntry $entry): TrashedTime => new TrashedTime(
            $entry->id(),
            $entry->workedOn(),
            $this->names->of($entry->membership()),
            $entry->minutes() ?? 0,
            $entry->task()?->title(),
            null === $entry->deletedBy() ? null : ($names[$entry->deletedBy()] ?? null),
            $entry->deletedAt() ?? throw new \LogicException('Time in the trash has its date.'),
            $owner || $entry->membership()->id() === $me,
        ), $entries);
    }

    public function trashCount(string $projectId): int
    {
        $count = $this->trashed($projectId, 'SELECT COUNT(e.id)', '')?->getSingleScalarResult() ?? 0;

        return is_numeric($count) ? (int) $count : 0;
    }

    /**
     * The query of the time in the trash of the project, within what the
     * person sees; null for whom sees no time of it.
     *
     * @return ?Query<mixed, mixed>
     */
    private function trashed(string $projectId, string $select, string $order): ?Query
    {
        $project = $this->entityManager->getRepository(ProjectRef::class)->findOneBy(['id' => $projectId]);
        if (!$project instanceof ProjectRef || !$this->me() instanceof Membership || !$this->visibility->canManage()) {
            return null;
        }
        $seen = $this->visibility->seenRecorded('p', 't');

        return $this->seen($seen, $this->entityManager
            ->createQuery($select.self::FROM.$seen->joins.' WHERE e.project = :project AND e.deletedAt IS NOT NULL'.$seen->where.$order))
            ->setParameter('project', $project->id());
    }

    /**
     * The entries seen, those in the trash or on a task in the trash left out.
     *
     * @param list<TimeEntry> $entries
     *
     * @return list<TimeEntryRow>
     */
    private function rows(array $entries, ?Membership $me): array
    {
        $owner = $this->owner->isOwner();
        $rows = [];
        foreach ($entries as $entry) {
            $task = $entry->task();
            if (!$entry->isDeleted() && true !== $task?->isDeleted() && $this->visibility->seesWorkOn($entry->project(), $task)) {
                $rows[] = $this->row($entry, $me?->id(), $owner);
            }
        }

        return $rows;
    }

    /**
     * @param ?string               $me      the membership of the signed-in person
     * @param bool                  $owner   whether they are an owner of the organisation
     * @param array<string, string> $numbers invoice numbers by invoice id, for the lines that name them
     */
    private function row(TimeEntry $entry, ?string $me, bool $owner, array $numbers = []): TimeEntryRow
    {
        $invoiceId = $entry->invoiceId();

        $mine = $entry->membership()->id() === $me;

        return new TimeEntryRow(
            $entry->id(),
            $entry->project()->id(),
            $entry->project()->name(),
            $entry->task()?->id(),
            $entry->task()?->title(),
            $entry->membership()->id(),
            $this->names->of($entry->membership()),
            $entry->workedOn(),
            $entry->minutes(),
            $entry->startedAt(),
            $entry->endedAt(),
            $entry->note(),
            $entry->isBillable(),
            $entry->isRunning(),
            $entry->isInvoiced(),
            !$entry->isInvoiced() && ($mine || $owner),
            $entry->project()->client()?->displayName(),
            $invoiceId,
            null === $invoiceId ? null : $numbers[$invoiceId] ?? null,
            $entry->project()->client()?->id(),
        );
    }

    /**
     * The numbers of the invoices that billed the entries.
     *
     * @param list<TimeEntry> $entries
     *
     * @return array<string, string> by invoice id
     */
    private function invoiceNumbers(array $entries): array
    {
        $ids = array_values(array_unique(array_filter(array_map(static fn (TimeEntry $entry): ?string => $entry->invoiceId(), $entries), static fn (?string $id): bool => null !== $id)));

        return [] === $ids ? [] : $this->invoices->numbersOf($ids);
    }

    /**
     * @param list<TimeEntryRow> $rows
     */
    private function total(array $rows): int
    {
        return array_sum(array_map(static fn (TimeEntryRow $row): int => $row->minutes ?? 0, $rows));
    }

    /**
     * The active membership of the signed-in person.
     */
    private function me(): ?Membership
    {
        $userId = $this->actor->userId();
        $membership = null === $userId ? null : $this->people->membershipOf($userId);

        return $membership instanceof Membership && $membership->isActive() ? $membership : null;
    }
}
