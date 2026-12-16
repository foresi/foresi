<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Privacy\Application\Erasure;

use Foresi\Audit\Application\AuditCorrelation;
use Foresi\Party\Contract\RestrictedContacts;
use Foresi\Privacy\Application\Erasure\Ledger\ErasureLedger;
use Foresi\Privacy\Application\Erasure\Ledger\LedgerLine;
use Foresi\Privacy\Application\PrivacyAccess;
use Foresi\Privacy\Application\PrivacyRefused;
use Foresi\Privacy\Application\PrivacyRequests;
use Foresi\Privacy\Application\RequestReads;
use Foresi\Privacy\Application\Sources;
use Foresi\Privacy\Application\Subjects;
use Foresi\Privacy\Contract\Event\SubjectErased;
use Foresi\Privacy\Domain\ErasedRecord;
use Foresi\Privacy\Domain\ErasureRun;
use Foresi\Privacy\Domain\ErasureRunKind;
use Foresi\Privacy\Domain\HistoryErasure;
use Foresi\Privacy\Domain\PrivacyRequest;
use Foresi\Privacy\Domain\RequestRuleBroken;
use Foresi\Shared\Contract\Event\EventRecorder;
use Foresi\Shared\Contract\Privacy\DataSubject;
use Foresi\Shared\Contract\Privacy\ErasureContext;
use Foresi\Shared\Contract\Privacy\ErasureResult;
use Foresi\Shared\Contract\Privacy\FoundBy;
use Foresi\Shared\Contract\Privacy\FoundRecord;
use Foresi\Shared\Contract\Privacy\FoundRecords;
use Foresi\Shared\Contract\Privacy\RecordErasure;
use Foresi\Shared\Contract\UnitOfWork;
use Foresi\Shared\Domain\Id;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;

/**
 * The erasure of a person's data on their request (ADR 0058, GDPR Art. 17):
 * every module's source erases its records in one unit of work, each record
 * erased, deleted or retained on a legal basis. The plan is the same erasure
 * rehearsed and rolled back, so the owner sees exactly what confirming does.
 */
final readonly class Erasures
{
    /** The correlation of the audit entries an erasure writes, before the request's id. */
    public const string CORRELATION = 'privacy-erasure:';

    public function __construct(
        private PrivacyRequests $requests,
        private RequestReads $reads,
        private PrivacyAccess $access,
        private Subjects $subjects,
        private Sources $sources,
        private Rehearsal $rehearsal,
        private HistoryRedaction $histories,
        private AuditCorrelation $correlation,
        private RestrictedContacts $contacts,
        private ErasureLedger $ledger,
        private UnitOfWork $unit,
        private EventRecorder $events,
        private ClockInterface $clock,
        private LoggerInterface $logger,
    ) {
    }

    /**
     * What erasing the request's person does; once erased, what it did.
     *
     * @throws PrivacyRefused forbidden, not_found, closed, not_an_erasure
     */
    public function plan(string $requestId): ErasurePlan
    {
        $request = $this->reads->request($requestId);
        if ($request->erasedAt() instanceof \DateTimeImmutable) {
            return $this->done($request);
        }
        $this->rule($request->assertErasable(...));
        $subject = $this->subjects->of($request);
        $context = new ErasureContext($request->id(), $this->now());

        [$modules, $redacted] = $this->rehearsal->rehearse(fn (): array => \array_slice($this->eraseAll($subject, $context), 0, 2));

        return new ErasurePlan($request->id(), $modules, historyEntries: \count($redacted));
    }

    /**
     * Erases the request's person's data, as the plan showed; the request
     * stays open for the owner to answer the person and close it.
     *
     * @param list<string> $delete the deletable records the owner chose to delete whole, each "<record>:<id>", such as "attachment:0193…"
     *
     * @throws PrivacyRefused forbidden, not_found, closed, not_an_erasure, already_erased, delete_invalid
     */
    public function erase(string $requestId, array $delete = []): ErasurePlan
    {
        $request = $this->reads->request($requestId);
        $this->rule($request->assertErasable(...));
        $deletions = [];
        foreach ($delete as $chosen) {
            $parts = explode(':', $chosen, 2);
            if (2 !== \count($parts) || '' === $parts[0] || '' === $parts[1]) {
                throw PrivacyRefused::invalid('delete_invalid', 'delete', 'Name each record to delete as "<record>:<id>", as the plan gives it.');
            }
            $deletions[] = [$parts[0], $parts[1]];
        }
        $subject = $this->subjects->of($request);
        $now = $this->now();
        $context = new ErasureContext($request->id(), $now, $deletions);

        $run = Id::generate();
        $by = $this->access->userId();

        // The entries the erasure writes are one step of each record's history.
        $found = $this->correlation->within($this->correlation->current() ?? self::CORRELATION.$request->id(), fn (): array => $this->unit->run(function () use ($request, $subject, $context, $now, $run, $by): array {
            [$modules, $redacted, $found] = $this->eraseAll($subject, $context);
            $this->store($request->id(), $modules, $redacted, $now, $by, restrict: $subject);
            $this->requests->addRun(new ErasureRun($run, $request->id(), ErasureRunKind::Request, $subject->partyIds, $subject->userIds, $now));
            $this->rule(fn () => $request->erased($by, $now));
            $this->events->record(new SubjectErased($request->id(), $subject->partyIds, $subject->userIds));

            return $found;
        }));

        $this->keep(LedgerLine::of($run, $request->id(), ErasureRunKind::Request, $now, $by, $subject->partyIds, $subject->userIds, $deletions, $found));
        $this->afterwards($request->id(), $context);

        return $this->done($request);
    }

    /**
     * Restricts the person's contacts while the law keeps records about them
     * (GDPR Art. 18): to the last day of the longest period, or with no known
     * end when a period is unknown.
     *
     * @param list<?\DateTimeImmutable> $retainedUntil
     */
    private function restrict(DataSubject $subject, array $retainedUntil, \DateTimeImmutable $now): void
    {
        if ([] === $retainedUntil || [] === $subject->partyIds) {
            return;
        }
        $until = \in_array(null, $retainedUntil, true) ? null : max($retainedUntil);
        $this->contacts->restrict($subject->partyIds, $now, $until);
    }

    /**
     * Stores what the erasure did: the ledger of its records and of the
     * history it redacted, and the restriction of the person's contacts
     * while records about them are retained.
     *
     * @param list<ModuleErasure> $modules
     * @param list<RedactedEntry> $redacted
     */
    private function store(string $requestId, array $modules, array $redacted, \DateTimeImmutable $at, ?string $by, ?DataSubject $restrict = null): int
    {
        $retained = [];
        $count = 0;
        foreach ($modules as $module) {
            foreach ($module->records as $record) {
                $this->requests->addErased(ErasedRecord::of($requestId, $module->module, $record, $at));
                if (ErasureResult::Retained === $record->result) {
                    $retained[] = $record->retainedUntil;
                } else {
                    ++$count;
                }
            }
        }
        if ($restrict instanceof DataSubject) {
            $this->restrict($restrict, $retained, $at);
        }
        foreach ($redacted as $entry) {
            $this->requests->addHistoryErasure(new HistoryErasure($requestId, $entry->entryId, $entry->entityClass, $entry->entityId, $entry->fields, $at, $by));
        }

        return $count;
    }

    /**
     * Adds the stored erasure to the ledger file the backup carries (ADR 0064).
     * The erasure is not undone when it cannot: the operator is told at once,
     * as a backup restored before the line would lack it.
     */
    private function keep(LedgerLine $line): void
    {
        try {
            $this->ledger->append($line);
        } catch (\RuntimeException $failure) {
            $this->logger->critical('The erasure {run} of privacy request {request} is stored, but not in the erasure ledger: a restore would not apply it again. {reason}', ['run' => $line->id, 'request' => $line->requestId, 'reason' => $failure->getMessage(), 'exception' => $failure]);
        }
    }

    private function afterwards(string $requestId, ErasureContext $context): void
    {
        foreach ($context->workAfterwards() as $work) {
            try {
                $work();
            } catch (\Throwable $failure) {
                // The erasure is stored; a file left behind is logged for the operator, never undone.
                $this->logger->error('Work after the erasure of privacy request {request} failed: {reason}', ['request' => $requestId, 'reason' => $failure->getMessage(), 'exception' => $failure]);
            }
        }
    }

    /**
     * Erases the records retained until a day before today, request by
     * request (GDPR Art. 17(3)(b) ends with the period): each module erases
     * its own as it erases a record it need not keep, and the history of
     * those records is redacted.
     *
     * @return int how many retained records were erased or deleted
     */
    public function eraseEndedRetention(\DateTimeImmutable $today): int
    {
        $byRequest = [];
        foreach ($this->requests->retentionEnded($today) as $record) {
            $byRequest[$record->requestId()][$record->module()][] = new FoundRecord($record->record(), $record->recordId(), FoundBy::Contact);
        }
        $count = 0;
        foreach ($byRequest as $requestId => $modules) {
            $subject = $this->subjectOf($requestId);
            if (!$subject instanceof DataSubject) {
                continue;
            }
            $now = $this->now();
            $run = Id::generate();
            $context = new ErasureContext($requestId, $now, retentionEnded: true);
            $given = array_map(static fn (array $records): FoundRecords => new FoundRecords(...$records), $modules);
            $count += $this->correlation->within(self::CORRELATION.$requestId, fn (): int => $this->unit->run(function () use ($requestId, $subject, $context, $given, $now, $run): int {
                [$erasures, $redacted] = $this->eraseAll($subject, $context, $given);
                $this->requests->addRun(new ErasureRun($run, $requestId, ErasureRunKind::RetentionEnd, $subject->partyIds, $subject->userIds, $now));

                return $this->store($requestId, $erasures, $redacted, $now, null);
            }));
            $this->keep(LedgerLine::of($run, $requestId, ErasureRunKind::RetentionEnd, $now, null, $subject->partyIds, $subject->userIds, [], $given));
            $this->afterwards($requestId, $context);
        }

        return $count;
    }

    /**
     * Applies an erasure of the ledger again, unless it ran or was applied
     * here (ADR 0064): after a restore, the database lacks the erasures that
     * ran since its backup. Each module erases what it found then, as it did;
     * a record no longer there counts as deleted.
     *
     * @return bool whether it was applied
     */
    public function replay(LedgerLine $line): bool
    {
        if ([] !== $this->requests->knownRuns([$line->id])) {
            return false;
        }
        // The person's names and addresses, which the ledger does not hold, are still in the restored database.
        $subject = ErasureRunKind::Request === $line->kind ? $this->subjects->ofIds($line->partyIds, $line->userIds) : new DataSubject($line->partyIds, $line->userIds);
        $now = $this->now();
        $context = new ErasureContext($line->requestId, $now, $line->deletions, ErasureRunKind::RetentionEnd === $line->kind);
        $this->correlation->within(self::CORRELATION.$line->requestId, fn () => $this->unit->run(function () use ($line, $subject, $context, $now): void {
            [$modules, $redacted] = $this->eraseAll($subject, $context, $line->foundRecords());
            $request = ErasureRunKind::Request === $line->kind ? $this->requests->get($line->requestId) : null;
            $this->store($line->requestId, $modules, $redacted, $line->at, $line->by, ErasureRunKind::Request === $line->kind ? $subject : null);
            if ($request instanceof PrivacyRequest && !$request->erasedAt() instanceof \DateTimeImmutable) {
                try {
                    $request->erased($line->by, $line->at);
                } catch (RequestRuleBroken) {
                    // A request closed in the restored database stays as it is; its person is erased all the same.
                }
            }
            $this->requests->addRun(new ErasureRun($line->id, $line->requestId, $line->kind, $line->partyIds, $line->userIds, $line->at, $now));
        }));
        $this->afterwards($line->requestId, $context);

        return true;
    }

    /**
     * The person a request erased: its own when the request is still here,
     * else the one its last run erased.
     */
    private function subjectOf(string $requestId): ?DataSubject
    {
        $request = $this->requests->get($requestId);
        if ($request instanceof PrivacyRequest) {
            return new DataSubject(null === $request->partyId() ? [] : [$request->partyId()], null === $request->userId() ? [] : [$request->userId()]);
        }
        $run = $this->requests->lastRun($requestId);

        return $run instanceof ErasureRun ? new DataSubject($run->partyIds(), $run->userIds()) : null;
    }

    /**
     * Every module erases, then the history of what they erased or deleted
     * is redacted (ADR 0062).
     *
     * @param array<string, FoundRecords>|null $given the records to erase by module id, else what every module finds
     *
     * @return array{list<ModuleErasure>, list<RedactedEntry>, array<string, FoundRecords>} what each module did, the history redacted and what each found
     */
    private function eraseAll(DataSubject $subject, ErasureContext $context, ?array $given = null): array
    {
        $sources = $this->sources->all();
        $given ??= $this->sources->find($subject);
        $modules = [];
        $about = [];
        $mentioned = [];
        $whole = [];
        // Every module finds first, so none finds what another has erased already.
        foreach ($given as $module => $found) {
            if (!isset($sources[$module])) {
                // A module removed since it retained the records: nothing is left to erase.
                continue;
            }
            $outcome = $sources[$module]->erase($subject, $found, $context);
            $records = $this->covering($module, $found->all(), $outcome->records);
            $mentions = array_values(array_filter($found->all(), static fn (FoundRecord $record): bool => FoundBy::Mention === $record->by));
            $choices = array_values(array_filter($found->all(), static fn (FoundRecord $record): bool => FoundBy::Mention !== $record->by && $record->deletable));
            $modules[] = new ModuleErasure($module, $records, $mentions, $choices);
            $foundIds = array_column(array_map(fn (FoundRecord $record): array => [$record->id, $this->about($record->by)], $found->all()), 1, 0);
            foreach ($records as $record) {
                if (ErasureResult::Erased !== $record->result && ErasureResult::Deleted !== $record->result) {
                    $whole[] = $record->id;
                } elseif ($foundIds[$record->id] ?? true) {
                    // What a module erased beyond what it found is a part of a record about the person.
                    $about[$record->id] = true;
                } else {
                    $mentioned[$record->id] = false;
                }
            }
        }

        // A record found about the person in any module is about them.
        return [$modules, $this->histories->redact($subject, $about + $mentioned, $whole), $given];
    }

    /**
     * Whether a record found so is about the person, rather than work they
     * did for the firm or text that mentions them.
     */
    private function about(FoundBy $by): bool
    {
        return FoundBy::Contact === $by || FoundBy::EmailAddress === $by;
    }

    /**
     * The erasure of every found record, once each, in the order found.
     *
     * @param list<FoundRecord>   $found
     * @param list<RecordErasure> $erased
     *
     * @return list<RecordErasure>
     */
    private function covering(string $module, array $found, array $erased): array
    {
        $byRecord = [];
        foreach ($erased as $record) {
            $byRecord[$record->record."\0".$record->id] = $record;
        }
        $records = [];
        foreach ($found as $record) {
            $records[] = $byRecord[$record->record."\0".$record->id] ?? throw new \LogicException(\sprintf('The personal data source of %s did not say what it did with the %s %s.', $module, $record->record, $record->id));
            unset($byRecord[$record->record."\0".$record->id]);
        }

        // A source may erase more than it found, such as the parts of a record.
        return [...$records, ...array_values($byRecord)];
    }

    private function done(PrivacyRequest $request): ErasurePlan
    {
        $modules = [];
        foreach ($this->requests->erasedOf($request->id()) as $record) {
            $modules[$record->module()][] = $record->toErasure();
        }

        return new ErasurePlan(
            $request->id(),
            array_map(static fn (string $module, array $records): ModuleErasure => new ModuleErasure($module, $records), array_keys($modules), $modules),
            $request->erasedAt(),
            $this->requests->historyErasures($request->id()),
        );
    }

    /**
     * @param \Closure(): mixed $change
     */
    private function rule(\Closure $change): void
    {
        try {
            $change();
        } catch (RequestRuleBroken $broken) {
            throw PrivacyRefused::of($broken);
        }
    }

    private function now(): \DateTimeImmutable
    {
        return \DateTimeImmutable::createFromInterface($this->clock->now());
    }
}
