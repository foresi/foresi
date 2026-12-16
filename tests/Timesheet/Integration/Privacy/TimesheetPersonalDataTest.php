<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Tests\Timesheet\Integration\Privacy;

use Foresi\Identity\Domain\Membership;
use Foresi\Party\Domain\Party;
use Foresi\Privacy\Contract\PersonalValues;
use Foresi\Privacy\Contract\RecordValues;
use Foresi\Shared\Contract\Privacy\DataSubject;
use Foresi\Shared\Contract\Privacy\ErasureContext;
use Foresi\Shared\Contract\Privacy\ErasureResult;
use Foresi\Shared\Contract\Privacy\FoundBy;
use Foresi\Shared\Contract\Privacy\FoundRecord;
use Foresi\Shared\Contract\Privacy\FoundRecords;
use Foresi\Shared\Contract\Privacy\RecordErasure;
use Foresi\Shared\Domain\Id;
use Foresi\Tests\Support\Privacy\InMemoryPersonalDataExport;
use Foresi\Tests\Work\Application\WorkTestCase;
use Foresi\Timesheet\Domain\ProjectBudgetChange;
use Foresi\Timesheet\Domain\TimeEntry;
use Foresi\Timesheet\Integration\Privacy\TimesheetPersonalData;
use Foresi\Work\Domain\Project;
use Foresi\Work\Domain\WorkflowTemplate;

final class TimesheetPersonalDataTest extends WorkTestCase
{
    private Party $contact;
    private Project $internal;

    protected function setUp(): void
    {
        parent::setUp();
        $contact = $this->guest->party();
        self::assertInstanceOf(Party::class, $contact);
        $this->contact = $contact;
        $this->internal = new Project('Internal', null, WorkflowTemplate::Simple, $this->owner->user()->id(), $this->clock->now());
        $this->em->persist($this->internal);
    }

    public function testItFindsTheTimeOfThePersonWhatTheyLoggedAndTheMentions(): void
    {
        $worked = $this->entry($this->member, $this->owner, 'Design');
        $byGuest = $this->entry($this->guest, $this->owner, '');
        $logged = $this->entry($this->owner, $this->member, '');
        $mentioning = $this->entry($this->owner, $this->owner, 'Paired with MAREK Member');
        $this->entry($this->owner, $this->owner, 'Alone');
        $running = TimeEntry::started($this->internal, null, $this->owner, $this->clock->now(), $this->clock->now(), 'Marek', true, $this->owner->user()->id());
        $this->em->persist($running);
        $this->em->flush();

        $found = $this->source()->find($this->subject());

        self::assertEquals([
            new FoundRecord('time_entry', $worked->id(), FoundBy::User),
            new FoundRecord('time_entry', $byGuest->id(), FoundBy::Contact),
            new FoundRecord('time_entry', $logged->id(), FoundBy::User),
            new FoundRecord('time_entry', $mentioning->id(), FoundBy::Mention),
        ], $this->sorted($found->of('time_entry'), [$worked->id(), $byGuest->id(), $logged->id(), $mentioning->id()]));
        self::assertCount(4, $found);
    }

    public function testItFindsTheBudgetChangesThePersonMadeAndTheMentions(): void
    {
        $made = $this->budgetChange('Added', $this->member);
        $mentioning = $this->budgetChange('Asked by Member@Example.com', $this->owner);
        $this->budgetChange('Agreed', $this->owner);
        $this->em->flush();

        $found = $this->source()->find($this->subject());

        self::assertEquals([
            new FoundRecord('project_budget_change', $made->id(), FoundBy::User),
            new FoundRecord('project_budget_change', $mentioning->id(), FoundBy::Mention),
        ], $found->all());
    }

    public function testASubjectKnownOnlyByAContactFindsTheTimeOfTheirMembership(): void
    {
        $byGuest = $this->entry($this->guest, $this->owner, 'Marek Member');
        $this->budgetChange('Added', $this->member);
        $this->em->flush();

        $found = $this->source()->find(new DataSubject([$this->contact->id()], []));

        self::assertEquals([new FoundRecord('time_entry', $byGuest->id(), FoundBy::Contact)], $found->all());
    }

    public function testAnUnknownPersonFindsNothing(): void
    {
        $this->entry($this->member, $this->member, 'Marek Member');
        $this->budgetChange('Marek Member', $this->member);
        $this->em->flush();

        self::assertTrue($this->source()->find(new DataSubject([Id::generate()], [Id::generate()], ['nobody@example.com'], ['Nobody Known']))->isEmpty());
    }

    public function testItExportsTheValuesOfTheFoundRecords(): void
    {
        $entry = $this->entry($this->member, $this->owner, 'Design');
        $change = $this->budgetChange('Added', $this->member);
        $this->entry($this->owner, $this->owner, 'Alone');
        $this->em->flush();
        $this->em->clear();

        $export = new InMemoryPersonalDataExport();
        $this->source()->export($this->subject(), $this->source()->find($this->subject()), $export);

        self::assertSame(['time_entry', 'project_budget_change'], array_keys($export->records));
        self::assertSame([$entry->id()], array_keys($export->records['time_entry']));
        self::assertSame('Design', $export->valuesOf('time_entry', $entry->id())['note'] ?? null);
        self::assertSame(90, $export->valuesOf('time_entry', $entry->id())['minutes'] ?? null);
        self::assertSame($this->member->id(), $export->valuesOf('time_entry', $entry->id())['membership_id'] ?? null);
        self::assertSame('Added', $export->valuesOf('project_budget_change', $change->id())['note'] ?? null);
        self::assertSame([], $export->files);
    }

    public function testErasureKeepsTheTimeAndWhoWorkedAndReplacesTheMentions(): void
    {
        $worked = $this->entry($this->member, $this->owner, 'Design with Marek Member');
        $byGuest = $this->entry($this->guest, $this->owner, '');
        $mentioning = $this->entry($this->owner, $this->owner, 'Paired with member@example.com');
        $other = $this->entry($this->owner, $this->owner, 'Marek alone');
        $change = $this->budgetChange('Asked by MAREK MEMBER', $this->member);
        $this->em->flush();
        $context = new ErasureContext('request', $this->clock->now());

        $outcome = $this->source()->erase($this->subject(), $this->source()->find($this->subject()), $context);
        $this->em->flush();
        $this->em->clear();

        $results = array_map(static fn (RecordErasure $record): array => [$record->record, $record->id, $record->result], $outcome->records);
        self::assertEqualsCanonicalizing([
            ['time_entry', $worked->id(), ErasureResult::Erased],
            ['time_entry', $byGuest->id(), ErasureResult::Erased],
            ['time_entry', $mentioning->id(), ErasureResult::Erased],
            ['project_budget_change', $change->id(), ErasureResult::Erased],
        ], $results);
        $entry = $this->em->find(TimeEntry::class, $worked->id());
        self::assertSame('Design with [erased]', $entry?->note());
        self::assertSame(90, $entry->minutes());
        self::assertSame($this->member->id(), $entry->membership()->id());
        self::assertSame('Paired with [erased]', $this->em->find(TimeEntry::class, $mentioning->id())?->note());
        self::assertSame('Marek alone', $this->em->find(TimeEntry::class, $other->id())?->note());
        $stored = $this->em->find(ProjectBudgetChange::class, $change->id());
        self::assertSame('Asked by [erased]', $stored?->note());
        self::assertSame($this->member->user()->id(), $stored->createdBy());
        self::assertSame([], $context->workAfterwards());
    }

    public function testErasureOfARecordGoneSinceItWasFoundSaysItIsDeleted(): void
    {
        $gone = Id::generate();
        $entry = $this->entry($this->member, $this->owner, 'Design');
        $this->em->flush();

        $outcome = $this->source()->erase($this->subject(), new FoundRecords(new FoundRecord('time_entry', $gone, FoundBy::User), new FoundRecord('time_entry', $entry->id(), FoundBy::User)), new ErasureContext('request', $this->clock->now()));

        self::assertEquals([RecordErasure::deleted('time_entry', $gone), RecordErasure::erased('time_entry', $entry->id())], $outcome->records);
    }

    public function testErasureRefusesARecordOfAKindTimesheetDoesNotHave(): void
    {
        $this->expectException(\LogicException::class);
        $this->expectExceptionMessageIsOrContains('Timesheet has no record of the kind "invoice".');

        $this->source()->erase($this->subject(), new FoundRecords(new FoundRecord('invoice', Id::generate(), FoundBy::User)), new ErasureContext('request', $this->clock->now()));
    }

    private function source(): TimesheetPersonalData
    {
        $container = self::getContainer();

        return new TimesheetPersonalData($this->em, $container->get(RecordValues::class), $container->get(PersonalValues::class));
    }

    /**
     * The member by their user, and the guest by the contact they represent.
     */
    private function subject(): DataSubject
    {
        return new DataSubject([$this->contact->id()], [$this->member->user()->id()], ['member@example.com'], ['Marek Member']);
    }

    private function entry(Membership $worker, Membership $logger, string $note): TimeEntry
    {
        $entry = TimeEntry::logged($this->internal, null, $worker, $this->clock->now(), 90, null, null, $note, true, $logger->user()->id(), $this->clock->now());
        $this->em->persist($entry);

        return $entry;
    }

    private function budgetChange(string $note, Membership $creator): ProjectBudgetChange
    {
        $change = new ProjectBudgetChange($this->internal, $this->clock->now(), 600, $note, null, $creator->user()->id(), $this->clock->now());
        $this->em->persist($change);

        return $change;
    }

    /**
     * The found records in the order of the ids, which a fresh schema does not keep.
     *
     * @param list<FoundRecord> $found
     * @param list<string>      $ids
     *
     * @return list<FoundRecord>
     */
    private function sorted(array $found, array $ids): array
    {
        $order = array_flip($ids);
        usort($found, static fn (FoundRecord $a, FoundRecord $b): int => ($order[$a->id] ?? \PHP_INT_MAX) <=> ($order[$b->id] ?? \PHP_INT_MAX));

        return $found;
    }
}
