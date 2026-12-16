<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Tests\Calendar\Integration\Privacy;

use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use Foresi\Calendar\Domain\CalendarFeed;
use Foresi\Calendar\Integration\Privacy\CalendarPersonalData;
use Foresi\Privacy\Contract\RecordValues;
use Foresi\Shared\Contract\Privacy\DataSubject;
use Foresi\Shared\Contract\Privacy\ErasureContext;
use Foresi\Shared\Contract\Privacy\FoundBy;
use Foresi\Shared\Contract\Privacy\FoundRecord;
use Foresi\Shared\Contract\Privacy\FoundRecords;
use Foresi\Shared\Domain\Id;
use Foresi\Tests\Support\Privacy\InMemoryPersonalDataExport;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Clock\Clock;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Clock\NativeClock;

final class CalendarPersonalDataTest extends KernelTestCase
{
    private const string USER = '01900000-0000-7000-8000-00000000a001';
    private const string OTHER_USER = '01900000-0000-7000-8000-00000000a002';

    private EntityManagerInterface $em;
    private MockClock $clock;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->em = self::getContainer()->get('doctrine.orm.entity_manager');
        $tool = new SchemaTool($this->em);
        $metadata = $this->em->getMetadataFactory()->getAllMetadata();
        $tool->dropSchema($metadata);
        $tool->createSchema($metadata);
        $this->clock = new MockClock('2026-12-14 09:00:00', 'UTC');
        Clock::set($this->clock);
    }

    protected function tearDown(): void
    {
        Clock::set(new NativeClock());
        parent::tearDown();
    }

    public function testFindsTheFeedsOfTheUserRevokedOnesToo(): void
    {
        $phone = $this->feed(self::USER, 'Phone');
        $laptop = $this->feed(self::USER, 'Laptop');
        $laptop->revoke($this->clock->now());
        $this->feed(self::OTHER_USER, 'Phone');
        $this->em->flush();

        $found = $this->source()->find(new DataSubject(['01900000-0000-7000-8000-00000000c001'], [self::USER]));

        self::assertEqualsCanonicalizing(
            [new FoundRecord('calendar_feed', $phone->id(), FoundBy::User), new FoundRecord('calendar_feed', $laptop->id(), FoundBy::User)],
            $found->all(),
        );
        self::assertCount(2, $found);
    }

    public function testFindsNothingForAContactWithoutAUser(): void
    {
        $this->feed(self::USER, 'Phone');
        $this->em->flush();

        self::assertTrue($this->source()->find(new DataSubject(['01900000-0000-7000-8000-00000000c001'], []))->isEmpty());
    }

    public function testExportsTheFeedWithoutTheHashOfItsToken(): void
    {
        $feed = $this->feed(self::USER, 'Phone');
        $this->em->flush();
        $this->em->clear();
        $subject = new DataSubject([], [self::USER]);
        $export = new InMemoryPersonalDataExport();

        $this->source()->export($subject, $this->source()->find($subject), $export);

        self::assertSame(['calendar_feed' => [$feed->id()]], array_map(array_keys(...), $export->records));
        $values = $export->valuesOf('calendar_feed', $feed->id());
        self::assertNotNull($values);
        self::assertSame('Phone', $values['name']);
        self::assertSame(self::USER, $values['user_id']);
        self::assertSame('2026-12-14T09:00:00.000000+00:00', $values['created_at']);
        self::assertArrayNotHasKey('token_hash', $values);
        self::assertSame([], $export->files);
    }

    public function testExportsNothingForNothingFound(): void
    {
        $this->feed(self::USER, 'Phone');
        $this->em->flush();
        $export = new InMemoryPersonalDataExport();

        $this->source()->export(new DataSubject([], [self::USER]), new FoundRecords(), $export);

        self::assertSame([], $export->records);
    }

    public function testDeletesTheFeedsOfTheUser(): void
    {
        $phone = $this->feed(self::USER, 'Phone');
        $laptop = $this->feed(self::USER, 'Laptop');
        $laptop->revoke($this->clock->now());
        $other = $this->feed(self::OTHER_USER, 'Phone');
        $this->em->flush();
        $subject = new DataSubject([], [self::USER]);
        $context = new ErasureContext(Id::generate(), $this->clock->now());

        $outcome = $this->source()->erase($subject, $this->source()->find($subject), $context);
        $this->em->flush();
        $this->em->clear();

        self::assertEqualsCanonicalizing(
            ['calendar_feed '.$phone->id().' deleted', 'calendar_feed '.$laptop->id().' deleted'],
            array_map(static fn (\Foresi\Shared\Contract\Privacy\RecordErasure $one): string => $one->record.' '.$one->id.' '.$one->result->value, $outcome->records),
        );
        self::assertNull($this->em->find(CalendarFeed::class, $phone->id()));
        self::assertNull($this->em->find(CalendarFeed::class, $laptop->id()));
        self::assertNotNull($this->em->find(CalendarFeed::class, $other->id()));
        self::assertSame([], $context->workAfterwards());
    }

    public function testAFeedGoneSinceItWasFoundIsDeletedAllTheSame(): void
    {
        $gone = Id::generate();

        $outcome = $this->source()->erase(new DataSubject([], [self::USER]), new FoundRecords(new FoundRecord('calendar_feed', $gone, FoundBy::User)), new ErasureContext(Id::generate(), $this->clock->now()));

        self::assertSame(['calendar_feed '.$gone.' deleted'], array_map(static fn (\Foresi\Shared\Contract\Privacy\RecordErasure $one): string => $one->record.' '.$one->id.' '.$one->result->value, $outcome->records));
    }

    private function source(): CalendarPersonalData
    {
        return new CalendarPersonalData($this->em, self::getContainer()->get(RecordValues::class));
    }

    private function feed(string $userId, string $name): CalendarFeed
    {
        $feed = new CalendarFeed($userId, $name, hash('sha256', $name.$userId), $this->clock->now());
        $this->em->persist($feed);

        return $feed;
    }
}
