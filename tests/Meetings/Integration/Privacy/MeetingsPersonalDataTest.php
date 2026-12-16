<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Tests\Meetings\Integration\Privacy;

use Foresi\Identity\Domain\Membership;
use Foresi\Meetings\Domain\ActionItem;
use Foresi\Meetings\Domain\Attendee;
use Foresi\Meetings\Domain\Meeting;
use Foresi\Meetings\Domain\MeetingLink;
use Foresi\Meetings\Domain\MeetingSeries;
use Foresi\Meetings\Domain\SeriesMember;
use Foresi\Meetings\Domain\SeriesVisibility;
use Foresi\Meetings\Integration\Privacy\MeetingsPersonalData;
use Foresi\Party\Domain\Party;
use Foresi\Privacy\Contract\PersonalValues;
use Foresi\Privacy\Contract\RecordValues;
use Foresi\Shared\Contract\Privacy\DataSubject;
use Foresi\Shared\Contract\Privacy\ErasureContext;
use Foresi\Shared\Contract\Privacy\ErasureOutcome;
use Foresi\Shared\Contract\Privacy\ErasureResult;
use Foresi\Shared\Contract\Privacy\FoundBy;
use Foresi\Shared\Contract\Privacy\FoundRecord;
use Foresi\Shared\Contract\Privacy\FoundRecords;
use Foresi\Shared\Contract\Privacy\RecordErasure;
use Foresi\Shared\Domain\Id;
use Foresi\Tests\Meetings\Support\MeetingsTestCase;
use Foresi\Tests\Support\Privacy\InMemoryPersonalDataExport;
use Symfony\Component\Clock\Clock;

final class MeetingsPersonalDataTest extends MeetingsTestCase
{
    private Party $contact;

    protected function setUp(): void
    {
        parent::setUp();
        $contact = $this->guest->party();
        self::assertInstanceOf(Party::class, $contact);
        $this->contact = $contact;
    }

    public function testItFindsTheMeetingsOfTheCreatorTheContactAndTheMentions(): void
    {
        $created = $this->meeting('Weekly', $this->member);
        $withContact = $this->meeting('Review', $this->owner);
        $link = $this->persist(new MeetingLink($withContact, 'contact', $this->contact->id()));
        $this->persist(new MeetingLink($withContact, 'project', $this->contact->id()));
        $minuted = $this->meeting('Planning', $this->owner, 'MORGAN member will send it.');
        $titled = $this->meeting('Call with Alex Guest', $this->owner);
        $other = $this->meeting('Retro', $this->owner, 'Morgan and Alex were away.');
        $this->persist(new MeetingLink($other, 'contact', Id::generate()));
        $this->em->flush();

        $found = $this->source()->find($this->subject());

        self::assertEquals([
            new FoundRecord('meeting', $created->id(), FoundBy::User),
            new FoundRecord('meeting', $withContact->id(), FoundBy::Contact),
            new FoundRecord('meeting', $minuted->id(), FoundBy::Mention),
            new FoundRecord('meeting', $titled->id(), FoundBy::Mention),
        ], $this->sorted($found->of('meeting'), [$created->id(), $withContact->id(), $minuted->id(), $titled->id()]));
        self::assertEquals([new FoundRecord('meeting_link', $link->id(), FoundBy::Contact)], $found->of('meeting_link'));
        self::assertCount(5, $found);
    }

    public function testItFindsTheAttendeesActionItemsAndSeries(): void
    {
        $meeting = $this->meeting('Retro', $this->owner);
        $this->persist(new Attendee($meeting, $this->owner->id()));
        $member = $this->persist(new Attendee($meeting, $this->member->id()));
        $guest = $this->persist(new Attendee($meeting, $this->guest->id()));
        $item = $this->persist(new ActionItem(Id::generate(), $meeting, Id::generate(), $this->member->user()->id(), Clock::get()->now()));
        $this->persist(new ActionItem(Id::generate(), $meeting, Id::generate(), $this->owner->user()->id(), Clock::get()->now()));
        $ownSeries = $this->series('Standup', $this->member);
        $agenda = $this->series('Board', $this->owner, 'Ask member@example.com for the numbers.');
        $named = $this->series('Alex Guest one to one', $this->owner);
        $joined = $this->series('Sales', $this->owner, 'Nobody we know.');
        $seriesMember = $this->persist(new SeriesMember($joined, $this->member->id(), true));
        $this->persist(new SeriesMember($joined, $this->owner->id(), true));
        $this->em->flush();

        $found = $this->source()->find($this->subject());

        self::assertEquals([
            new FoundRecord('meeting_attendee', $member->id(), FoundBy::User),
            new FoundRecord('meeting_attendee', $guest->id(), FoundBy::Contact),
        ], $this->sorted($found->of('meeting_attendee'), [$member->id(), $guest->id()]));
        self::assertEquals([new FoundRecord('meeting_action_item', $item->id(), FoundBy::User)], $found->of('meeting_action_item'));
        self::assertEquals([
            new FoundRecord('meeting_series', $ownSeries->id(), FoundBy::User),
            new FoundRecord('meeting_series', $agenda->id(), FoundBy::Mention),
            new FoundRecord('meeting_series', $named->id(), FoundBy::Mention),
        ], $this->sorted($found->of('meeting_series'), [$ownSeries->id(), $agenda->id(), $named->id()]));
        self::assertEquals([new FoundRecord('meeting_series_member', $seriesMember->id(), FoundBy::User)], $found->of('meeting_series_member'));
        self::assertCount(7, $found);
    }

    public function testASubjectKnownOnlyByAUserFindsNoMentionsAndNoContacts(): void
    {
        $created = $this->meeting('Weekly', $this->member);
        $withContact = $this->meeting('Call with Morgan Member', $this->owner);
        $this->persist(new MeetingLink($withContact, 'contact', $this->contact->id()));
        $this->em->flush();

        $found = $this->source()->find(new DataSubject([], [$this->member->user()->id()]));

        self::assertEquals([new FoundRecord('meeting', $created->id(), FoundBy::User)], $found->all());
    }

    public function testASubjectKnownOnlyByAContactFindsTheirLinksAndMemberships(): void
    {
        $meeting = $this->meeting('Review', $this->member);
        $link = $this->persist(new MeetingLink($meeting, 'contact', $this->contact->id()));
        $attendee = $this->persist(new Attendee($meeting, $this->guest->id()));
        $this->em->flush();

        $found = $this->source()->find(new DataSubject([$this->contact->id()], []));

        self::assertEquals([
            new FoundRecord('meeting', $meeting->id(), FoundBy::Contact),
            new FoundRecord('meeting_link', $link->id(), FoundBy::Contact),
            new FoundRecord('meeting_attendee', $attendee->id(), FoundBy::Contact),
        ], $found->all());
    }

    public function testAnUnknownPersonFindsNothing(): void
    {
        $this->meeting('Call with Morgan Member', $this->member);
        $this->em->flush();

        self::assertTrue($this->source()->find(new DataSubject([Id::generate()], [Id::generate()], ['nobody@example.com'], ['Nobody Known']))->isEmpty());
    }

    public function testItExportsTheValuesOfTheFoundRecords(): void
    {
        $meeting = $this->meeting('Weekly', $this->member, 'Notes.');
        $link = $this->persist(new MeetingLink($meeting, 'contact', $this->contact->id()));
        $attendee = $this->persist(new Attendee($meeting, $this->member->id()));
        $series = $this->series('Standup', $this->member);
        $this->series('Board', $this->owner);
        $this->em->flush();
        $this->em->clear();

        $export = new InMemoryPersonalDataExport();
        $this->source()->export($this->subject(), $this->source()->find($this->subject()), $export);

        self::assertSame(['meeting', 'meeting_link', 'meeting_attendee', 'meeting_series'], array_keys($export->records));
        self::assertSame('Notes.', $export->valuesOf('meeting', $meeting->id())['minutes'] ?? null);
        self::assertSame($this->contact->id(), $export->valuesOf('meeting_link', $link->id())['target_id'] ?? null);
        self::assertSame($this->member->id(), $export->valuesOf('meeting_attendee', $attendee->id())['membership_id'] ?? null);
        self::assertSame('Standup', $export->valuesOf('meeting_series', $series->id())['name'] ?? null);
        self::assertCount(1, $export->records['meeting_series']);
        self::assertSame([], $export->files);
    }

    public function testErasureReplacesTheMentionsInTheMeetingsAndDeletesTheLinkToTheContact(): void
    {
        $created = $this->meeting('Weekly with Morgan Member', $this->member, 'member@example.com shares the plan.');
        $withContact = $this->meeting('Review', $this->owner, 'Alex Guest liked it.');
        $link = $this->persist(new MeetingLink($withContact, 'contact', $this->contact->id()));
        $project = $this->persist(new MeetingLink($withContact, 'project', Id::generate()));
        $minuted = $this->meeting('Planning', $this->owner, 'MORGAN member will send it.');
        $other = $this->meeting('Retro', $this->owner, 'Morgan and Alex were away.');
        $this->em->flush();

        $outcome = $this->erase();

        self::assertEqualsCanonicalizing([
            ['meeting', $created->id(), ErasureResult::Erased],
            ['meeting', $withContact->id(), ErasureResult::Erased],
            ['meeting_link', $link->id(), ErasureResult::Deleted],
            ['meeting', $minuted->id(), ErasureResult::Erased],
        ], $this->results($outcome));
        $weekly = $this->em->find(Meeting::class, $created->id());
        self::assertSame('Weekly with [erased]', $weekly?->title());
        self::assertSame('[erased] shares the plan.', $weekly->minutes());
        self::assertSame($this->member->user()->id(), $weekly->createdBy());
        self::assertSame('[erased] liked it.', $this->em->find(Meeting::class, $withContact->id())?->minutes());
        self::assertSame('[erased] will send it.', $this->em->find(Meeting::class, $minuted->id())?->minutes());
        self::assertSame('Morgan and Alex were away.', $this->em->find(Meeting::class, $other->id())?->minutes());
        self::assertNull($this->em->find(MeetingLink::class, $link->id()));
        self::assertNotNull($this->em->find(MeetingLink::class, $project->id()));
    }

    public function testErasureKeepsTheAttendeesAndActionItemsAndTakesThePersonOutOfTheSeries(): void
    {
        $meeting = $this->meeting('Retro', $this->owner);
        $member = $this->persist(new Attendee($meeting, $this->member->id()));
        $guest = $this->persist(new Attendee($meeting, $this->guest->id()));
        $item = $this->persist(new ActionItem(Id::generate(), $meeting, Id::generate(), $this->member->user()->id(), Clock::get()->now()));
        $ownSeries = $this->series('Standup', $this->member, 'Morgan Member opens.');
        $agenda = $this->series('Board', $this->owner, 'Ask member@example.com for the numbers.');
        $joined = $this->series('Sales', $this->owner, 'Nobody we know.');
        $seriesMember = $this->persist(new SeriesMember($joined, $this->member->id(), true));
        $kept = $this->persist(new SeriesMember($joined, $this->owner->id(), true));
        $this->em->flush();

        $outcome = $this->erase();

        self::assertEqualsCanonicalizing([
            ['meeting_attendee', $member->id(), ErasureResult::Erased],
            ['meeting_attendee', $guest->id(), ErasureResult::Erased],
            ['meeting_action_item', $item->id(), ErasureResult::Erased],
            ['meeting_series', $ownSeries->id(), ErasureResult::Erased],
            ['meeting_series', $agenda->id(), ErasureResult::Erased],
            ['meeting_series_member', $seriesMember->id(), ErasureResult::Deleted],
        ], $this->results($outcome));
        self::assertSame($this->member->id(), $this->em->find(Attendee::class, $member->id())?->membershipId());
        self::assertNotNull($this->em->find(Attendee::class, $guest->id()));
        self::assertNotNull($this->em->find(ActionItem::class, $item->id()));
        self::assertSame('[erased] opens.', $this->em->find(MeetingSeries::class, $ownSeries->id())?->agendaTemplate());
        self::assertSame('Ask [erased] for the numbers.', $this->em->find(MeetingSeries::class, $agenda->id())?->agendaTemplate());
        self::assertNull($this->em->find(SeriesMember::class, $seriesMember->id()));
        self::assertNotNull($this->em->find(SeriesMember::class, $kept->id()));
    }

    public function testErasureErasesAMeetingWithThePersonAsAboutThemAndTheRestOnlyForItsMentions(): void
    {
        $created = $this->meeting('Weekly', $this->member);
        $withContact = $this->meeting('Review', $this->owner);
        $this->persist(new MeetingLink($withContact, 'contact', $this->contact->id()));
        $member = $this->persist(new Attendee($withContact, $this->member->id()));
        $guest = $this->persist(new Attendee($withContact, $this->guest->id()));
        $this->em->flush();
        $erased = new \ArrayObject();

        $this->source($this->recording($erased))->erase($this->subject(), $this->source()->find($this->subject()), new ErasureContext('request', Clock::get()->now()));

        self::assertEqualsCanonicalizing([
            ['eraseMentions', Meeting::class, $created->id()],
            ['erase', Meeting::class, $withContact->id()],
            ['eraseMentions', Attendee::class, $member->id()],
            ['eraseMentions', Attendee::class, $guest->id()],
        ], $this->calls($erased));
    }

    public function testErasureRefusesARecordOfAKindMeetingsDoesNotHave(): void
    {
        $this->expectException(\LogicException::class);
        $this->expectExceptionMessageIsOrContains('Meetings has no record of the kind "invoice".');

        $this->source()->erase($this->subject(), new FoundRecords(new FoundRecord('invoice', Id::generate(), FoundBy::User)), new ErasureContext('request', Clock::get()->now()));
    }

    public function testErasureOfARecordGoneSinceItWasFoundSaysItIsDeleted(): void
    {
        $gone = Id::generate();
        $meeting = $this->meeting('Weekly', $this->member);
        $this->em->flush();
        $context = new ErasureContext('request', Clock::get()->now());

        $outcome = $this->source()->erase($this->subject(), new FoundRecords(new FoundRecord('meeting', $gone, FoundBy::User), new FoundRecord('meeting', $meeting->id(), FoundBy::User)), $context);

        self::assertEquals([RecordErasure::deleted('meeting', $gone), RecordErasure::erased('meeting', $meeting->id())], $outcome->records);
        self::assertSame([], $context->workAfterwards());
    }

    /**
     * Finds and erases the subject's records, stores the erasure and forgets
     * the entities, so that what follows reads the database.
     */
    private function erase(): ErasureOutcome
    {
        $outcome = $this->source()->erase($this->subject(), $this->source()->find($this->subject()), new ErasureContext('request', Clock::get()->now()));
        $this->em->flush();
        $this->em->clear();

        return $outcome;
    }

    /**
     * @return list<array{string, string, ErasureResult}>
     */
    private function results(ErasureOutcome $outcome): array
    {
        return array_map(static fn (RecordErasure $record): array => [$record->record, $record->id, $record->result], $outcome->records);
    }

    private function source(?PersonalValues $personal = null): MeetingsPersonalData
    {
        $container = self::getContainer();

        return new MeetingsPersonalData($this->em, $container->get(RecordValues::class), $personal ?? $container->get(PersonalValues::class));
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

    /**
     * The member by their user, and the guest by the contact they represent.
     */
    private function subject(): DataSubject
    {
        return new DataSubject([$this->contact->id()], [$this->member->user()->id()], ['member@example.com'], ['Morgan Member', 'Alex Guest']);
    }

    private function meeting(string $title, Membership $creator, string $minutes = ''): Meeting
    {
        return $this->persist(new Meeting(null, $title, new \DateTimeImmutable('2026-11-26'), null, $minutes, $creator->user()->id(), Clock::get()->now()));
    }

    private function series(string $name, Membership $creator, string $agenda = ''): MeetingSeries
    {
        return $this->persist(new MeetingSeries($name, SeriesVisibility::Organisation, $agenda, null, $creator->user()->id(), Clock::get()->now()));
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
