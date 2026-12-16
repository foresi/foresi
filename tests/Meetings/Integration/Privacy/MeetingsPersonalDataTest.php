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
use Foresi\Privacy\Contract\RecordValues;
use Foresi\Shared\Contract\Privacy\DataSubject;
use Foresi\Shared\Contract\Privacy\ErasureContext;
use Foresi\Shared\Contract\Privacy\FoundBy;
use Foresi\Shared\Contract\Privacy\FoundRecord;
use Foresi\Shared\Contract\Privacy\FoundRecords;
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

    public function testErasureComesInALaterRelease(): void
    {
        $this->expectException(\LogicException::class);
        $this->expectExceptionMessageIsOrContains('Erasure of personal data comes in a later release.');

        $this->source()->erase($this->subject(), new FoundRecords(), new ErasureContext('request', Clock::get()->now()));
    }

    private function source(): MeetingsPersonalData
    {
        $values = self::getContainer()->get(RecordValues::class);

        return new MeetingsPersonalData($this->em, $values);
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
