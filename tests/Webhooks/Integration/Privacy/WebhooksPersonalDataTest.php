<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Tests\Webhooks\Integration\Privacy;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use Foresi\Privacy\Contract\RecordValues;
use Foresi\Shared\Contract\Privacy\DataSubject;
use Foresi\Shared\Contract\Privacy\ErasureContext;
use Foresi\Shared\Contract\Privacy\ErasureOutcome;
use Foresi\Shared\Contract\Privacy\FoundBy;
use Foresi\Shared\Contract\Privacy\FoundRecord;
use Foresi\Shared\Contract\Privacy\FoundRecords;
use Foresi\Shared\Contract\Privacy\RecordErasure;
use Foresi\Shared\Domain\Id;
use Foresi\Tests\Support\Privacy\InMemoryPersonalDataExport;
use Foresi\Webhooks\Domain\DisabledReason;
use Foresi\Webhooks\Domain\EndpointUrl;
use Foresi\Webhooks\Domain\EventTypes;
use Foresi\Webhooks\Domain\WebhookEndpoint;
use Foresi\Webhooks\Infrastructure\Dbal\WebhookDeliveryTable as T;
use Foresi\Webhooks\Integration\Privacy\WebhooksPersonalData;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Clock\MockClock;

/**
 * The webhooks answer a request about a person (ADR 0058): the endpoints they
 * own and the deliveries whose body names them, never a signing secret; and
 * their erasure.
 */
final class WebhooksPersonalDataTest extends KernelTestCase
{
    private const string PARTY = '019a0000-0000-7000-8000-00000000a001';
    private const string USER = '019a0000-0000-7000-8000-00000000b001';
    private const string OTHER_USER = '019a0000-0000-7000-8000-00000000b002';

    private EntityManagerInterface $em;
    private Connection $db;
    private WebhooksPersonalData $source;
    private MockClock $clock;

    protected function setUp(): void
    {
        self::bootKernel();
        $container = self::getContainer();
        $this->em = $container->get(EntityManagerInterface::class);
        $tool = new SchemaTool($this->em);
        $metadata = $this->em->getMetadataFactory()->getAllMetadata();
        $tool->dropSchema($metadata);
        $tool->createSchema($metadata);
        $this->db = $this->em->getConnection();
        $this->clock = new MockClock('2026-12-10 09:00:00', 'UTC');
        $this->source = new WebhooksPersonalData($this->em, $container->get(RecordValues::class));
    }

    public function testFindsTheEndpointsOfTheUserAndTheDeliveriesNamingThem(): void
    {
        $own = $this->endpoint(self::USER);
        $this->endpoint(self::OTHER_USER);
        $byContact = $this->delivery($own, ['data' => ['contact_id' => self::PARTY]]);
        $byUser = $this->delivery($own, ['data' => ['user_id' => strtoupper(self::USER)]]);
        $byName = $this->delivery($own, ['data' => ['name' => 'Jana Nováková']]);
        $byAddress = $this->delivery($own, ['data' => ['email' => 'JANA@example.com']]);
        $this->delivery($own, ['data' => ['name' => 'Sam Sample', 'email' => 'sam@example.com', 'contact_id' => '019a0000-0000-7000-8000-00000000a002']]);

        $found = $this->source->find(new DataSubject([self::PARTY], [self::USER], ['jana@example.com'], ['Jana Nováková']));

        self::assertEqualsCanonicalizing([
            new FoundRecord('webhook_endpoint', $own, FoundBy::User),
            new FoundRecord('webhook_delivery', $byContact, FoundBy::Contact),
            new FoundRecord('webhook_delivery', $byUser, FoundBy::User),
            new FoundRecord('webhook_delivery', $byName, FoundBy::Mention),
            new FoundRecord('webhook_delivery', $byAddress, FoundBy::Mention),
        ], $found->all());
    }

    public function testTheContactComesBeforeTheUserAndTheMention(): void
    {
        $endpoint = $this->endpoint(self::OTHER_USER);
        $delivery = $this->delivery($endpoint, ['data' => ['contact_id' => self::PARTY, 'user_id' => self::USER, 'name' => 'Jana Nováková']]);
        $byUser = $this->delivery($endpoint, ['data' => ['user_id' => self::USER, 'name' => 'Jana Nováková']]);

        $found = $this->source->find(new DataSubject([self::PARTY], [self::USER], [], ['Jana Nováková']));

        self::assertEqualsCanonicalizing([
            new FoundRecord('webhook_delivery', $delivery, FoundBy::Contact),
            new FoundRecord('webhook_delivery', $byUser, FoundBy::User),
        ], $found->all());
    }

    public function testFindsAMentionWrittenWithLettersOutsideAscii(): void
    {
        $endpoint = $this->endpoint(self::OTHER_USER);
        $escaped = $this->delivery($endpoint, ['data' => ['name' => 'Šárka Dvořáková']]);
        $lowercase = $this->delivery($endpoint, ['data' => ['note' => 'call šárka dvořáková']]);
        $this->delivery($endpoint, ['data' => ['name' => 'Šárka Novotná']]);
        $this->delivery($endpoint, ['data' => ['name' => 'Hana Nováková']]);
        $this->delivery($endpoint, ['data' => ['name' => 'Jana Novákové']]);

        $found = $this->source->find(new DataSubject([], [self::USER], [], ['Šárka Dvořáková', 'Jana Nováková']));

        self::assertEqualsCanonicalizing([
            new FoundRecord('webhook_delivery', $escaped, FoundBy::Mention),
            new FoundRecord('webhook_delivery', $lowercase, FoundBy::Mention),
        ], $found->all());
    }

    public function testALikeWildcardInANameMatchesOnlyItself(): void
    {
        $endpoint = $this->endpoint(self::OTHER_USER);
        $exact = $this->delivery($endpoint, ['data' => ['name' => 'Ja!na_Nov%ák']]);
        $this->delivery($endpoint, ['data' => ['name' => 'Ja!naXNov%ák']]);
        $this->delivery($endpoint, ['data' => ['name' => 'Ja!na_NovYYák']]);
        $this->delivery($endpoint, ['data' => ['name' => 'Jana_Nov%ák']]);

        $found = $this->source->find(new DataSubject([], [self::USER], [], ['Ja!na_Nov%ák']));

        self::assertEquals([new FoundRecord('webhook_delivery', $exact, FoundBy::Mention)], $found->all());
    }

    public function testFindsNothingOfOtherPeople(): void
    {
        $endpoint = $this->endpoint(self::OTHER_USER);
        $this->delivery($endpoint, ['data' => ['name' => 'Sam Sample', 'email' => 'sam@example.com']]);

        self::assertTrue($this->source->find(new DataSubject([self::PARTY], [self::USER], ['jana@example.com'], ['Jana Nováková']))->isEmpty());
        self::assertTrue($this->source->find(new DataSubject([self::PARTY], []))->isEmpty());
    }

    public function testExportsTheEndpointWithoutItsSecretAndTheDelivery(): void
    {
        $endpoint = $this->endpoint(self::USER);
        $this->endpoint(self::USER);
        $delivery = $this->delivery($endpoint, ['data' => ['contact_id' => self::PARTY]]);
        $this->delivery($endpoint, ['data' => ['contact_id' => self::PARTY]]);
        $subject = new DataSubject([self::PARTY], [self::USER]);
        $export = new InMemoryPersonalDataExport();

        $this->source->export($subject, new FoundRecords(
            new FoundRecord('webhook_endpoint', $endpoint, FoundBy::User),
            new FoundRecord('webhook_delivery', $delivery, FoundBy::Contact),
        ), $export);

        $values = $export->valuesOf('webhook_endpoint', $endpoint);
        self::assertNotNull($values);
        self::assertSame('https://hooks.example.com/'.$endpoint, $values['url']);
        self::assertSame(self::USER, $values['owner_id']);
        self::assertArrayNotHasKey('secret', $values);
        self::assertArrayNotHasKey('previous_secret', $values);
        self::assertStringNotContainsString('sealed-secret', (string) json_encode($export->records));
        self::assertSame([
            'id' => $delivery,
            'endpoint_id' => $endpoint,
            'event_id' => $delivery,
            'event_type' => 'contacts.contact.updated',
            'kind' => 'event',
            'body' => ['type' => 'contacts.contact.updated', 'data' => ['contact_id' => self::PARTY]],
            'status' => 'failed',
            'attempts' => 3,
            'last_status_code' => 500,
            'created_at' => '2026-12-10T09:00:00.000000+00:00',
            'next_attempt_at' => null,
            'finished_at' => '2026-12-10T09:05:00.000000+00:00',
        ], $export->valuesOf('webhook_delivery', $delivery));
        self::assertCount(1, $export->records['webhook_endpoint']);
        self::assertCount(1, $export->records['webhook_delivery']);
        self::assertSame([], $export->files);
    }

    public function testExportsNothingWhenNothingWasFound(): void
    {
        $this->endpoint(self::USER);
        $export = new InMemoryPersonalDataExport();

        $this->source->export(new DataSubject([], [self::USER]), new FoundRecords(), $export);

        self::assertSame([], $export->records);
    }

    public function testErasureReplacesThePersonInTheBodiesOfTheDeliveriesAndKeepsTheIds(): void
    {
        $endpoint = $this->endpoint(self::OTHER_USER);
        $byContact = $this->delivery($endpoint, ['data' => ['contact_id' => self::PARTY, 'name' => 'Jana Nováková', 'url' => 'https://app.example.com/contacts']]);
        $byAddress = $this->delivery($endpoint, ['data' => ['emails' => ['JANA@example.com', 'sam@example.com']]]);
        $other = $this->delivery($endpoint, ['data' => ['name' => 'Sam Sample']]);
        $subject = new DataSubject([self::PARTY], [], ['jana@example.com'], ['Jana Nováková']);
        $context = new ErasureContext('request', $this->clock->now());

        $outcome = $this->source->erase($subject, $this->source->find($subject), $context);

        self::assertEqualsCanonicalizing([
            RecordErasure::erased('webhook_delivery', $byContact),
            RecordErasure::erased('webhook_delivery', $byAddress),
        ], $outcome->records);
        self::assertSame(json_encode(['type' => 'contacts.contact.updated', 'data' => ['contact_id' => self::PARTY, 'name' => '[erased]', 'url' => 'https://app.example.com/contacts']], \JSON_THROW_ON_ERROR), $this->body($byContact), 'Encoded as the fan-out encodes a body.');
        self::assertSame(['type' => 'contacts.contact.updated', 'data' => ['emails' => ['[erased]', 'sam@example.com']]], json_decode($this->body($byAddress), true));
        self::assertSame(['type' => 'contacts.contact.updated', 'data' => ['name' => 'Sam Sample']], json_decode($this->body($other), true));
        self::assertSame([], $context->workAfterwards());
    }

    public function testErasureTurnsOffTheEndpointsOfTheUserAndKeepsThemTheFirms(): void
    {
        $own = $this->endpoint(self::USER, 'CRM of Jana Nováková');
        $other = $this->endpoint(self::OTHER_USER);
        $subject = new DataSubject([], [self::USER], [], ['Jana Nováková']);

        $outcome = $this->source->erase($subject, new FoundRecords(new FoundRecord('webhook_endpoint', $own, FoundBy::User)), new ErasureContext('request', $this->clock->now()));
        $this->em->flush();
        $this->em->clear();

        self::assertEquals(new ErasureOutcome(RecordErasure::erased('webhook_endpoint', $own)), $outcome);
        $stored = $this->em->find(WebhookEndpoint::class, $own);
        self::assertNotNull($stored);
        self::assertFalse($stored->isActive());
        self::assertSame(DisabledReason::OwnerLostAccess, $stored->disabledReason());
        self::assertSame('CRM of [erased]', $stored->description());
        self::assertSame(self::USER, $stored->ownerId());
        self::assertTrue($this->em->find(WebhookEndpoint::class, $other)?->isActive());
    }

    public function testErasureCutsALongerDescriptionToItsLengthInLetters(): void
    {
        $tail = str_repeat('ž', WebhookEndpoint::DESCRIPTION_MAX_LENGTH - 7);
        $own = $this->endpoint(self::USER, 'Eva Li '.$tail);
        $subject = new DataSubject([], [self::USER], [], ['Eva Li']);

        $this->source->erase($subject, new FoundRecords(new FoundRecord('webhook_endpoint', $own, FoundBy::User)), new ErasureContext('request', $this->clock->now()));
        $this->em->flush();
        $this->em->clear();

        self::assertSame('[erased] '.str_repeat('ž', WebhookEndpoint::DESCRIPTION_MAX_LENGTH - 9), $this->em->find(WebhookEndpoint::class, $own)?->description());
    }

    public function testErasureOfARecordThatIsGoneSaysItIsDeleted(): void
    {
        $gone = Id::generate();

        $outcome = $this->source->erase(new DataSubject([], [self::USER]), new FoundRecords(new FoundRecord('webhook_delivery', $gone, FoundBy::User)), new ErasureContext('request', $this->clock->now()));

        self::assertEquals(new ErasureOutcome(RecordErasure::deleted('webhook_delivery', $gone)), $outcome);
    }

    private function body(string $id): string
    {
        $body = $this->db->fetchOne('SELECT '.T::BODY.' FROM '.T::DELIVERY.' WHERE '.T::ID.' = ?', [$id]);
        self::assertIsString($body);

        return $body;
    }

    private function endpoint(string $ownerId, string $description = 'Our CRM'): string
    {
        $id = Id::generate();
        $this->em->persist(WebhookEndpoint::create($id, new EndpointUrl('https://hooks.example.com/'.$id), $description, EventTypes::of(['contacts.*']), 1, 'sealed-secret', $ownerId, $this->clock->now()));
        $this->em->flush();

        return $id;
    }

    /**
     * @param array<string, mixed> $body
     */
    private function delivery(string $endpointId, array $body): string
    {
        $id = Id::generate();
        $this->db->insert(T::DELIVERY, [
            T::ID => $id,
            T::ENDPOINT_ID => $endpointId,
            T::EVENT_ID => $id,
            T::EVENT_TYPE => 'contacts.contact.updated',
            T::BODY => json_encode(['type' => 'contacts.contact.updated', ...$body], \JSON_THROW_ON_ERROR),
            T::STATUS => T::STATUS_FAILED,
            T::ATTEMPTS => 3,
            T::NEXT_ATTEMPT_AT => null,
            T::LAST_STATUS_CODE => 500,
            T::KIND => T::KIND_EVENT,
            T::CREATED_AT => $this->clock->now(),
            T::FINISHED_AT => $this->clock->now()->modify('+5 minutes'),
        ], [
            T::NEXT_ATTEMPT_AT => Types::DATETIME_IMMUTABLE,
            T::CREATED_AT => Types::DATETIME_IMMUTABLE,
            T::FINISHED_AT => Types::DATETIME_IMMUTABLE,
        ]);

        return $id;
    }
}
