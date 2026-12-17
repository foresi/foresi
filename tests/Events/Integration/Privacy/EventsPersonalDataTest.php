<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Tests\Events\Integration\Privacy;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use Foresi\Events\Infrastructure\Dbal\EventLogTable as T;
use Foresi\Events\Integration\Privacy\EventsPersonalData;
use Foresi\Shared\Contract\Privacy\DataSubject;
use Foresi\Shared\Contract\Privacy\ErasureContext;
use Foresi\Shared\Contract\Privacy\ErasureOutcome;
use Foresi\Shared\Contract\Privacy\FoundBy;
use Foresi\Shared\Contract\Privacy\FoundRecord;
use Foresi\Shared\Contract\Privacy\FoundRecords;
use Foresi\Shared\Contract\Privacy\RecordErasure;
use Foresi\Shared\Domain\Id;
use Foresi\Tests\Support\Privacy\InMemoryPersonalDataExport;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Clock\MockClock;

/**
 * The event log answers a request about a person (ADR 0058): the events about
 * their contact or user, those their user caused and those whose data names
 * them; their erasure takes the person's names out of the data.
 */
final class EventsPersonalDataTest extends KernelTestCase
{
    private const string PARTY = '019a0000-0000-7000-8000-00000000a001';
    private const string OTHER_PARTY = '019a0000-0000-7000-8000-00000000a002';
    private const string USER = '019a0000-0000-7000-8000-00000000b001';
    private const string OTHER_USER = '019a0000-0000-7000-8000-00000000b002';

    private Connection $db;
    private EventsPersonalData $source;
    private MockClock $clock;

    protected function setUp(): void
    {
        self::bootKernel();
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $tool = new SchemaTool($em);
        $metadata = $em->getMetadataFactory()->getAllMetadata();
        $tool->dropSchema($metadata);
        $tool->createSchema($metadata);
        $this->db = $em->getConnection();
        $this->clock = new MockClock('2026-12-10 09:00:00', 'UTC');
        $this->source = new EventsPersonalData($this->db);
    }

    public function testFindsTheEventsAboutThePerson(): void
    {
        $aboutContact = $this->event('contact', self::PARTY, []);
        $namingContact = $this->event('deal', Id::generate(), ['client_id' => self::PARTY]);
        $aboutUser = $this->event('user', self::USER, []);
        $byUser = $this->event('task', Id::generate(), [], self::USER);
        $namingUser = $this->event('task', Id::generate(), ['assignee_ids' => [self::USER]]);
        $byName = $this->event('contact', self::OTHER_PARTY, ['note' => 'Met Jana Nováková today']);
        $byAddress = $this->event('contact', self::OTHER_PARTY, ['email' => 'Jana@Example.com']);
        $this->event('contact', self::OTHER_PARTY, ['name' => 'Sam Sample', 'email' => 'sam@example.com'], self::OTHER_USER);

        $found = $this->source->find(new DataSubject([self::PARTY], [self::USER], ['jana@example.com'], ['Jana Nováková']));

        self::assertEqualsCanonicalizing([
            new FoundRecord('event', $aboutContact, FoundBy::Contact),
            new FoundRecord('event', $namingContact, FoundBy::Contact),
            new FoundRecord('event', $aboutUser, FoundBy::User),
            new FoundRecord('event', $byUser, FoundBy::User),
            new FoundRecord('event', $namingUser, FoundBy::User),
            new FoundRecord('event', $byName, FoundBy::Mention),
            new FoundRecord('event', $byAddress, FoundBy::Mention),
        ], $found->all());
    }

    public function testTheContactComesBeforeTheUserAndTheMention(): void
    {
        $both = $this->event('contact', self::PARTY, ['name' => 'Jana Nováková'], self::USER);
        $userAndName = $this->event('contact', self::OTHER_PARTY, ['name' => 'Jana Nováková'], self::USER);

        $found = $this->source->find(new DataSubject([self::PARTY], [self::USER], [], ['Jana Nováková']));

        self::assertEqualsCanonicalizing([
            new FoundRecord('event', $both, FoundBy::Contact),
            new FoundRecord('event', $userAndName, FoundBy::User),
        ], $found->all());
    }

    public function testFindsANameWithLettersOutsideAsciiWhateverItsCase(): void
    {
        $asWritten = $this->event('contact', self::OTHER_PARTY, ['name' => 'Šárka Dvořáková']);
        $lowercase = $this->event('contact', self::OTHER_PARTY, ['note' => 'call šárka dvořáková']);
        $this->event('contact', self::OTHER_PARTY, ['name' => 'Šárka Novotná']);
        $this->event('contact', self::OTHER_PARTY, ['name' => 'Hana Nováková']);
        $this->event('contact', self::OTHER_PARTY, ['name' => 'Jana Novákové']);

        $found = $this->source->find(new DataSubject([], [self::USER], [], ['Šárka Dvořáková', 'Jana Nováková']));

        self::assertEqualsCanonicalizing([
            new FoundRecord('event', $asWritten, FoundBy::Mention),
            new FoundRecord('event', $lowercase, FoundBy::Mention),
        ], $found->all());
    }

    public function testALikeWildcardInANameMatchesOnlyItself(): void
    {
        $exact = $this->event('contact', self::OTHER_PARTY, ['name' => 'Ja!na_Nov%ák']);
        $this->event('contact', self::OTHER_PARTY, ['name' => 'Ja!naXNov%ák']);
        $this->event('contact', self::OTHER_PARTY, ['name' => 'Ja!na_NovYYák']);
        $this->event('contact', self::OTHER_PARTY, ['name' => 'Jana_Nov%ák']);

        $found = $this->source->find(new DataSubject([], [self::USER], [], ['Ja!na_Nov%ák']));

        self::assertEquals([new FoundRecord('event', $exact, FoundBy::Mention)], $found->all());
    }

    public function testFindsNothingOfOtherPeople(): void
    {
        $this->event('contact', self::OTHER_PARTY, ['name' => 'Sam Sample', 'email' => 'sam@example.com'], self::OTHER_USER);

        self::assertTrue($this->source->find(new DataSubject([self::PARTY], [self::USER], ['jana@example.com'], ['Jana Nováková']))->isEmpty());
        self::assertTrue($this->source->find(new DataSubject([], [self::USER]))->isEmpty());
        self::assertTrue($this->source->find(new DataSubject([self::PARTY], []))->isEmpty());
    }

    public function testExportsTheFoundEventsWithTheirColumns(): void
    {
        $event = $this->event('contact', self::PARTY, ['contact_id' => self::PARTY, 'name' => 'Jana Nováková'], self::USER, 7);
        $this->event('contact', self::PARTY, []);
        $export = new InMemoryPersonalDataExport();

        $this->source->export(new DataSubject([self::PARTY], []), new FoundRecords(new FoundRecord('event', $event, FoundBy::Contact)), $export);

        self::assertSame(['event' => [$event => [
            'id' => $event,
            'name' => 'contacts.contact.updated',
            'version' => 1,
            'position' => 7,
            'occurred_at' => '2026-12-10T09:00:00.000000+00:00',
            'subject_type' => 'contact',
            'subject_id' => self::PARTY,
            'data' => ['contact_id' => self::PARTY, 'name' => 'Jana Nováková'],
            'correlation_id' => 'correlation',
            'actor_kind' => 'user',
            'user_id' => self::USER,
            'api_token_id' => null,
        ]]], $export->records);
        self::assertSame([], $export->files);
    }

    public function testExportsNothingWhenNothingWasFound(): void
    {
        $this->event('contact', self::PARTY, []);
        $export = new InMemoryPersonalDataExport();

        $this->source->export(new DataSubject([self::PARTY], []), new FoundRecords(), $export);

        self::assertSame([], $export->records);
    }

    public function testErasureReplacesThePersonInTheDataOfTheirEventsAndKeepsTheIds(): void
    {
        $aboutContact = $this->event('contact', self::PARTY, ['name' => 'Jana Nováková', 'amount' => '1200.00']);
        $byUser = $this->event('task', Id::generate(), ['assignee_ids' => [self::USER]], self::USER);
        $byAddress = $this->event('contact', self::OTHER_PARTY, ['emails' => ['JANA@example.com', 'sam@example.com'], 'note' => 'Met jana nováková']);
        $other = $this->event('contact', self::OTHER_PARTY, ['name' => 'Sam Sample'], self::OTHER_USER);
        $subject = new DataSubject([self::PARTY], [self::USER], ['jana@example.com'], ['Jana Nováková']);
        $context = new ErasureContext('request', $this->clock->now());

        $outcome = $this->source->erase($subject, $this->source->find($subject), $context);

        self::assertEqualsCanonicalizing([
            RecordErasure::erased('event', $aboutContact),
            RecordErasure::erased('event', $byUser),
            RecordErasure::erased('event', $byAddress),
        ], $outcome->records);
        self::assertSame(['name' => '[erased]', 'amount' => '1200.00'], $this->data($aboutContact));
        self::assertSame(['assignee_ids' => [self::USER]], $this->data($byUser));
        self::assertSame(['emails' => ['[erased]', 'sam@example.com'], 'note' => 'Met [erased]'], $this->data($byAddress));
        self::assertSame(['name' => 'Sam Sample'], $this->data($other));
        self::assertSame(self::PARTY, $this->db->fetchOne('SELECT '.T::SUBJECT_ID.' FROM '.T::LOG.' WHERE '.T::ID.' = ?', [$aboutContact]));
        self::assertSame(self::USER, $this->db->fetchOne('SELECT '.T::USER_ID.' FROM '.T::LOG.' WHERE '.T::ID.' = ?', [$byUser]));
        self::assertSame([], $context->workAfterwards());
        self::assertTrue($this->source->find(new DataSubject([Id::generate()], [], ['jana@example.com'], ['Jana Nováková']))->isEmpty());
    }

    public function testErasureOfAnEventThatIsGoneSaysItIsDeleted(): void
    {
        $gone = Id::generate();

        $outcome = $this->source->erase(new DataSubject([self::PARTY], []), new FoundRecords(new FoundRecord('event', $gone, FoundBy::Contact)), new ErasureContext('request', $this->clock->now()));

        self::assertEquals(new ErasureOutcome(RecordErasure::deleted('event', $gone)), $outcome);
    }

    /**
     * @return array<mixed>
     */
    private function data(string $id): array
    {
        $json = $this->db->fetchOne('SELECT '.T::DATA.' FROM '.T::LOG.' WHERE '.T::ID.' = ?', [$id]);
        self::assertIsString($json);
        $data = json_decode($json, true, flags: \JSON_THROW_ON_ERROR);
        self::assertIsArray($data);

        return $data;
    }

    /**
     * @param array<string, mixed> $data
     */
    private function event(string $subjectType, string $subjectId, array $data, ?string $userId = null, ?int $position = null): string
    {
        $id = Id::generate();
        $this->db->insert(T::LOG, [
            T::ID => $id,
            T::NAME => 'contacts.contact.updated',
            T::VERSION => 1,
            T::OCCURRED_AT => $this->clock->now(),
            T::SUBJECT_TYPE => $subjectType,
            T::SUBJECT_ID => $subjectId,
            T::DATA => $data,
            T::CORRELATION_ID => 'correlation',
            T::ACTOR_KIND => null === $userId ? 'system' : 'user',
            T::USER_ID => $userId,
            T::API_TOKEN_ID => null,
            T::POSITION => $position,
        ], [
            T::OCCURRED_AT => Types::DATETIME_IMMUTABLE,
            T::DATA => Types::JSON,
        ]);

        return $id;
    }
}
