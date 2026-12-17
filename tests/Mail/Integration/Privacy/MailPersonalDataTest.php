<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Tests\Mail\Integration\Privacy;

use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use Foresi\Country\CountryBundle;
use Foresi\Country\Integration\Privacy\CzechRepublic\CzechRetentionRules;
use Foresi\Mail\Application\InboundFiles;
use Foresi\Mail\Contract\RetainedMessages;
use Foresi\Mail\Domain\InboundAddress;
use Foresi\Mail\Domain\InboundChannel;
use Foresi\Mail\Domain\MailMessage;
use Foresi\Mail\Integration\Privacy\MailPersonalData;
use Foresi\Party\Domain\Address;
use Foresi\Party\Domain\LegalEntity;
use Foresi\Party\Domain\RegistrationNumber;
use Foresi\Party\Domain\VatStatus;
use Foresi\Privacy\Contract\PersonalValues;
use Foresi\Privacy\Contract\RecordValues;
use Foresi\Privacy\Contract\Retention;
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
use Symfony\Component\Clock\Clock;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Clock\NativeClock;

/**
 * The mail a person's request finds: the messages they sent or whose subject
 * names them, with their raw files, and their own inbound addresses; and how
 * their erasure removes, retains or erases each. The firm is Czech: a message
 * a record holds is kept ten years from the end of the year it came in.
 */
final class MailPersonalDataTest extends KernelTestCase
{
    private EntityManagerInterface $em;
    private MockClock $clock;
    private string $userId;
    private InboundAddress $theirs;
    private InboundAddress $other;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->em = self::getContainer()->get('doctrine.orm.entity_manager');
        $tool = new SchemaTool($this->em);
        $metadata = $this->em->getMetadataFactory()->getAllMetadata();
        $tool->dropSchema($metadata);
        $tool->createSchema($metadata);
        $this->clock = new MockClock('2026-11-20 10:00:00', 'UTC');
        Clock::set($this->clock);
        $this->userId = Id::generate();
        $this->theirs = $this->address($this->userId, 'Jana inbox');
        $this->other = $this->address(Id::generate(), 'Petr inbox');
        $this->address(null, 'Bank feed');
        $this->em->persist(new LegalEntity('Example Firm', new RegistrationNumber('CZ', '12345679'), null, new Address('Example Street 1', 'Example City', '100 00', 'CZ'), VatStatus::NotRegistered, ''));
        $this->em->flush();
    }

    protected function tearDown(): void
    {
        Clock::set(new NativeClock());
        parent::tearDown();
    }

    public function testItFindsTheAddressesOfTheUser(): void
    {
        $found = $this->source()->find(new DataSubject([], [$this->userId]));

        self::assertEquals([new FoundRecord(MailPersonalData::ADDRESS, $this->theirs->id(), FoundBy::User)], $found->all());
    }

    public function testItFindsTheMessagesFromTheAddressWhateverItsCase(): void
    {
        $sent = $this->message('Jana.Novakova@Example.com', 'Order 17');
        $this->message('petr.example@example.com', 'Order 18');
        $this->em->flush();

        $found = $this->source()->find(new DataSubject([Id::generate()], [], ['jana.novakova@example.com']));

        self::assertEquals([new FoundRecord(MailPersonalData::MESSAGE, $sent->id(), FoundBy::EmailAddress)], $found->all());
    }

    public function testItFindsTheMessagesWhoseSubjectMentionsTheNameOrTheAddress(): void
    {
        $named = $this->message('petr.example@example.com', 'Meeting with JANA Nováková');
        $addressed = $this->message('petr.example@example.com', 'Ask jana.novakova@example.com first');
        $both = $this->message('jana.novakova@example.com', 'From Jana Nováková');
        $this->message('petr.example@example.com', 'Weekly report');
        $this->message(null, 'Jana N. called');
        $this->em->flush();

        $found = $this->source()->find($this->jana());

        self::assertCount(4, $found);
        self::assertCount(3, $found->of(MailPersonalData::MESSAGE));
        self::assertEquals(new FoundRecord(MailPersonalData::MESSAGE, $both->id(), FoundBy::EmailAddress), $this->one($found, $both->id()));
        self::assertEquals(new FoundRecord(MailPersonalData::MESSAGE, $named->id(), FoundBy::Mention), $this->one($found, $named->id()));
        self::assertEquals(new FoundRecord(MailPersonalData::MESSAGE, $addressed->id(), FoundBy::Mention), $this->one($found, $addressed->id()));
    }

    public function testItFindsNothingOfAnotherPerson(): void
    {
        $this->message('petr.example@example.com', 'Weekly report');
        $this->em->flush();

        self::assertTrue($this->source()->find(new DataSubject([Id::generate()], [Id::generate()], ['nobody@example.com'], ['Nobody Example']))->isEmpty());
        self::assertTrue($this->source()->find(new DataSubject([Id::generate()], []))->isEmpty());
    }

    public function testItExportsTheMessagesWithTheirRawFiles(): void
    {
        $message = $this->message('jana.novakova@example.com', 'Order 17', "From: jana.novakova@example.com\r\n\r\nHello\r\n");
        $this->message('petr.example@example.com', 'Weekly report');
        $this->em->flush();
        $export = new InMemoryPersonalDataExport();

        $this->source()->export($this->jana(), $this->source()->find($this->jana()), $export);

        $values = $export->valuesOf(MailPersonalData::MESSAGE, $message->id());
        self::assertNotNull($values);
        self::assertSame('jana.novakova@example.com', $values['from_address']);
        self::assertSame('Order 17', $values['subject']);
        self::assertSame($this->other->id(), $values['address_id']);
        self::assertCount(1, $export->records[MailPersonalData::MESSAGE]);
        self::assertSame([['record' => MailPersonalData::MESSAGE, 'id' => $message->id(), 'name' => $message->id().'.eml', 'path' => $this->directory().'/'.$message->rawKey()]], $export->files);
        self::assertSame("From: jana.novakova@example.com\r\n\r\nHello\r\n", file_get_contents($export->files[0]['path']));
    }

    public function testItExportsTheAddressesWithoutTheirToken(): void
    {
        $export = new InMemoryPersonalDataExport();

        $this->source()->export($this->jana(), $this->source()->find($this->jana()), $export);

        $values = $export->valuesOf(MailPersonalData::ADDRESS, $this->theirs->id());
        self::assertNotNull($values);
        self::assertSame('Jana inbox', $values['label']);
        self::assertSame($this->userId, $values['owner_user_id']);
        self::assertArrayNotHasKey('token_hash', $values);
        self::assertSame([MailPersonalData::ADDRESS], array_keys($export->records));
        self::assertCount(1, $export->records[MailPersonalData::ADDRESS]);
    }

    public function testItLeavesOutARawFileThatIsMissingOrOutsideTheDirectory(): void
    {
        $missing = $this->message('jana.novakova@example.com', 'Order 17', null);
        $outside = $this->message('jana.novakova@example.com', 'Order 18', null, '../'.Id::generate().'.eml');
        $this->em->flush();
        $stray = $this->directory().'/'.$outside->rawKey();
        @mkdir(\dirname($stray), 0o700, true);
        file_put_contents($stray, 'stray');
        $export = new InMemoryPersonalDataExport();

        try {
            $this->source()->export($this->jana(), new FoundRecords(
                new FoundRecord(MailPersonalData::MESSAGE, $missing->id(), FoundBy::EmailAddress),
                new FoundRecord(MailPersonalData::MESSAGE, $outside->id(), FoundBy::EmailAddress),
            ), $export);
        } finally {
            unlink($stray);
        }

        self::assertCount(2, $export->records[MailPersonalData::MESSAGE]);
        self::assertSame([], $export->files);
    }

    public function testErasureRemovesTheMessagesThePersonSentAndTheirRawFilesOnceItIsStored(): void
    {
        $sent = $this->message('Jana.Novakova@Example.com', 'Order 17', "From: jana.novakova@example.com\r\n\r\nHello\r\n");
        $other = $this->message('petr.example@example.com', 'Weekly report');
        $this->em->flush();
        $path = $this->directory().'/'.$sent->rawKey();
        $context = $this->context();

        $outcome = $this->source()->erase($this->jana(), new FoundRecords(new FoundRecord(MailPersonalData::MESSAGE, $sent->id(), FoundBy::EmailAddress)), $context);
        $this->em->flush();
        $this->em->clear();

        self::assertEquals(new ErasureOutcome(RecordErasure::deleted(MailPersonalData::MESSAGE, $sent->id())), $outcome);
        self::assertNull($this->em->find(MailMessage::class, $sent->id()));
        self::assertNotNull($this->em->find(MailMessage::class, $other->id()));
        self::assertFileExists($path, 'The file goes only once the erasure is stored.');
        self::assertCount(1, $context->workAfterwards());

        foreach ($context->workAfterwards() as $work) {
            $work();
        }

        self::assertFileDoesNotExist($path);
        self::assertFileExists($this->directory().'/'.$other->rawKey());
    }

    public function testErasureKeepsAMessageARetainedRecordHoldsUnchanged(): void
    {
        if (!class_exists(CountryBundle::class)) {
            self::markTestSkipped('The periods are those of the rules of the Country module.');
        }
        $kept = $this->message('jana.novakova@example.com', 'Statement for Jana Nováková');
        $this->em->flush();
        $context = $this->context();

        $outcome = $this->source([$kept->id()])->erase($this->jana(), new FoundRecords(new FoundRecord(MailPersonalData::MESSAGE, $kept->id(), FoundBy::EmailAddress)), $context);
        $this->em->flush();
        $this->em->clear();

        self::assertEquals(new ErasureOutcome(RecordErasure::retained(MailPersonalData::MESSAGE, $kept->id(), CzechRetentionRules::LEGAL_BASIS, new \DateTimeImmutable('2036-12-31'))), $outcome);
        $stored = $this->em->find(MailMessage::class, $kept->id());
        self::assertNotNull($stored);
        self::assertSame('jana.novakova@example.com', $stored->fromAddress());
        self::assertSame('Statement for Jana Nováková', $stored->subject());
        self::assertSame([], $context->workAfterwards());
        self::assertFileExists($this->directory().'/'.$kept->rawKey());
    }

    public function testErasureKeepsAMessageFromTheEndOfTheYearItCameIn(): void
    {
        if (!class_exists(CountryBundle::class)) {
            self::markTestSkipped('The periods are those of the rules of the Country module.');
        }
        $this->clock->modify('2027-01-01 00:30:00');
        $kept = $this->message('jana.novakova@example.com', 'Invoice 2027001', sentAt: new \DateTimeImmutable('2026-12-31 23:50:00'));
        $this->em->flush();

        $outcome = $this->source([$kept->id()])->erase($this->jana(), new FoundRecords(new FoundRecord(MailPersonalData::MESSAGE, $kept->id(), FoundBy::EmailAddress)), $this->context());

        self::assertEquals(new ErasureOutcome(RecordErasure::retained(MailPersonalData::MESSAGE, $kept->id(), CzechRetentionRules::LEGAL_BASIS, new \DateTimeImmutable('2037-12-31'))), $outcome);
    }

    public function testWhenItsPeriodEndsAKeptMessageIsRemovedWithItsRawFileWhateverItsSubject(): void
    {
        $sent = $this->message('jana.novakova@example.com', 'Invoice 17', "From: jana.novakova@example.com\r\n\r\nHello\r\n");
        $named = $this->message('petr.example@example.com', 'Invoice of Jana Nováková');
        $other = $this->message('petr.example@example.com', 'Weekly report');
        $this->em->flush();
        $gone = Id::generate();
        $paths = [$this->directory().'/'.$sent->rawKey(), $this->directory().'/'.$named->rawKey()];
        $retained = new class implements RetainedMessages {
            /** @var list<list<string>> */
            public array $asked = [];

            public function retained(array $messageIds): array
            {
                $this->asked[] = $messageIds;

                return $messageIds;
            }
        };
        $context = new ErasureContext(Id::generate(), $this->clock->now(), retentionEnded: true);

        $outcome = new MailPersonalData($this->em, self::getContainer()->get(RecordValues::class), self::getContainer()->get(PersonalValues::class), self::getContainer()->get(Retention::class), $this->directory(), [$retained])->erase(new DataSubject([Id::generate()], []), new FoundRecords(
            new FoundRecord(MailPersonalData::MESSAGE, $sent->id(), FoundBy::Contact),
            new FoundRecord(MailPersonalData::MESSAGE, $named->id(), FoundBy::Contact),
            new FoundRecord(MailPersonalData::MESSAGE, $gone, FoundBy::Contact),
        ), $context);
        $this->em->flush();
        $this->em->clear();

        self::assertEquals(new ErasureOutcome(
            RecordErasure::deleted(MailPersonalData::MESSAGE, $sent->id()),
            RecordErasure::deleted(MailPersonalData::MESSAGE, $named->id()),
            RecordErasure::deleted(MailPersonalData::MESSAGE, $gone),
        ), $outcome);
        self::assertSame([], $retained->asked, 'A record holding it keeps it no longer.');
        self::assertNull($this->em->find(MailMessage::class, $sent->id()));
        self::assertNull($this->em->find(MailMessage::class, $named->id()));
        self::assertNotNull($this->em->find(MailMessage::class, $other->id()));
        self::assertFileExists($paths[0], 'The file goes only once the erasure is stored.');
        self::assertCount(2, $context->workAfterwards());

        foreach ($context->workAfterwards() as $work) {
            $work();
        }

        self::assertFileDoesNotExist($paths[0]);
        self::assertFileDoesNotExist($paths[1]);
        self::assertFileExists($this->directory().'/'.$other->rawKey());
    }

    public function testErasureTakesThePersonOutOfTheSubjectOfAMessageThatMentionsThem(): void
    {
        $mention = $this->message('petr.example@example.com', 'Meeting with JANA Nováková');
        $this->em->flush();
        $context = $this->context();

        $outcome = $this->source()->erase($this->jana(), new FoundRecords(new FoundRecord(MailPersonalData::MESSAGE, $mention->id(), FoundBy::Mention)), $context);
        $this->em->flush();
        $this->em->clear();

        self::assertEquals(new ErasureOutcome(RecordErasure::erased(MailPersonalData::MESSAGE, $mention->id())), $outcome);
        $stored = $this->em->find(MailMessage::class, $mention->id());
        self::assertNotNull($stored);
        self::assertSame('Meeting with [erased]', $stored->subject());
        self::assertSame('petr.example@example.com', $stored->fromAddress());
        self::assertSame([], $context->workAfterwards());
    }

    public function testErasureRevokesTheAddressesOfThePersonAndTakesTheirNameOutOfTheLabel(): void
    {
        $this->theirs->rename('Inbox of Jana Nováková');
        $this->em->flush();

        $outcome = $this->source()->erase($this->jana(), new FoundRecords(new FoundRecord(MailPersonalData::ADDRESS, $this->theirs->id(), FoundBy::User)), $this->context());
        $this->em->flush();
        $this->em->clear();

        self::assertEquals(new ErasureOutcome(RecordErasure::erased(MailPersonalData::ADDRESS, $this->theirs->id())), $outcome);
        $stored = $this->em->find(InboundAddress::class, $this->theirs->id());
        self::assertNotNull($stored);
        self::assertTrue($stored->isRevoked());
        self::assertEquals($this->clock->now(), $stored->revokedAt());
        self::assertSame('Inbox of [erased]', $stored->label());
        self::assertSame($this->userId, $stored->ownerUserId());
        self::assertFalse($this->em->find(InboundAddress::class, $this->other->id())?->isRevoked());
    }

    public function testErasureOfARecordThatIsGoneSaysItIsDeleted(): void
    {
        $gone = Id::generate();

        $outcome = $this->source()->erase($this->jana(), new FoundRecords(new FoundRecord(MailPersonalData::MESSAGE, $gone, FoundBy::EmailAddress)), $this->context());

        self::assertEquals(new ErasureOutcome(RecordErasure::deleted(MailPersonalData::MESSAGE, $gone)), $outcome);
    }

    public function testErasureAnswersForEachRecordInTurnWhateverTheOneBeforeGot(): void
    {
        if (!class_exists(CountryBundle::class)) {
            self::markTestSkipped('The periods are those of the rules of the Country module.');
        }
        $gone = Id::generate();
        $kept = $this->message('jana.novakova@example.com', 'Statement 1');
        $mention = $this->message('petr.example@example.com', 'Meeting with Jana Nováková');
        $alsoKept = $this->message('jana.novakova@example.com', 'Statement 2');
        $sent = $this->message('jana.novakova@example.com', 'Order 17');
        $alsoSent = $this->message('jana.novakova@example.com', 'Order 18');
        $this->em->flush();
        $context = $this->context();

        $outcome = $this->source([$kept->id(), $alsoKept->id()])->erase($this->jana(), new FoundRecords(
            new FoundRecord(MailPersonalData::MESSAGE, $gone, FoundBy::EmailAddress),
            new FoundRecord(MailPersonalData::MESSAGE, $kept->id(), FoundBy::EmailAddress),
            new FoundRecord(MailPersonalData::MESSAGE, $mention->id(), FoundBy::Mention),
            new FoundRecord(MailPersonalData::MESSAGE, $alsoKept->id(), FoundBy::EmailAddress),
            new FoundRecord(MailPersonalData::MESSAGE, $sent->id(), FoundBy::EmailAddress),
            new FoundRecord(MailPersonalData::MESSAGE, $alsoSent->id(), FoundBy::EmailAddress),
        ), $context);
        $this->em->flush();
        $this->em->clear();

        $until = new \DateTimeImmutable('2036-12-31');
        self::assertEquals(new ErasureOutcome(
            RecordErasure::deleted(MailPersonalData::MESSAGE, $gone),
            RecordErasure::retained(MailPersonalData::MESSAGE, $kept->id(), CzechRetentionRules::LEGAL_BASIS, $until),
            RecordErasure::erased(MailPersonalData::MESSAGE, $mention->id()),
            RecordErasure::retained(MailPersonalData::MESSAGE, $alsoKept->id(), CzechRetentionRules::LEGAL_BASIS, $until),
            RecordErasure::deleted(MailPersonalData::MESSAGE, $sent->id()),
            RecordErasure::deleted(MailPersonalData::MESSAGE, $alsoSent->id()),
        ), $outcome);
        self::assertSame('Statement 1', $this->em->find(MailMessage::class, $kept->id())?->subject());
        self::assertSame('Meeting with [erased]', $this->em->find(MailMessage::class, $mention->id())?->subject());
        self::assertSame('Statement 2', $this->em->find(MailMessage::class, $alsoKept->id())?->subject());
        self::assertNull($this->em->find(MailMessage::class, $sent->id()));
        self::assertNull($this->em->find(MailMessage::class, $alsoSent->id()));
        self::assertCount(2, $context->workAfterwards());
    }

    public function testErasureAsksTheRetainedRecordsNothingWhenItFindsNoMessage(): void
    {
        $retained = new class implements RetainedMessages {
            /** @var list<list<string>> */
            public array $asked = [];

            public function retained(array $messageIds): array
            {
                $this->asked[] = $messageIds;

                return [];
            }
        };
        $source = new MailPersonalData($this->em, self::getContainer()->get(RecordValues::class), self::getContainer()->get(PersonalValues::class), self::getContainer()->get(Retention::class), $this->directory(), [$retained]);

        $source->erase($this->jana(), new FoundRecords(new FoundRecord(MailPersonalData::ADDRESS, $this->theirs->id(), FoundBy::User)), $this->context());

        self::assertSame([], $retained->asked);
    }

    public function testErasureLeavesARawFileThatIsNotTheMessagesOwn(): void
    {
        $other = $this->message('petr.example@example.com', 'Weekly report');
        $borrowed = $this->message('jana.novakova@example.com', 'Order 17', null, $other->rawKey());
        $outside = $this->message('jana.novakova@example.com', 'Order 18', null);
        $this->em->flush();
        $this->em->getConnection()->update('mail_message', ['raw_key' => '../'.$outside->id().'.eml'], ['id' => $outside->id()]);
        $this->em->clear();
        $context = $this->context();

        $outcome = $this->source()->erase($this->jana(), new FoundRecords(
            new FoundRecord(MailPersonalData::MESSAGE, $borrowed->id(), FoundBy::EmailAddress),
            new FoundRecord(MailPersonalData::MESSAGE, $outside->id(), FoundBy::EmailAddress),
        ), $context);

        self::assertEquals(new ErasureOutcome(
            RecordErasure::deleted(MailPersonalData::MESSAGE, $borrowed->id()),
            RecordErasure::deleted(MailPersonalData::MESSAGE, $outside->id()),
        ), $outcome);
        self::assertSame([], $context->workAfterwards(), 'Only a file named after the message itself, in the directory, goes.');
        self::assertFileExists($this->directory().'/'.$other->rawKey());
    }

    public function testErasureCutsTheLabelOfAnAddressToItsLengthInCharacters(): void
    {
        $this->theirs->rename('Jo '.str_repeat('ž', InboundAddress::MAX_LABEL - 3));
        $this->em->flush();

        $this->source()->erase(new DataSubject([], [$this->userId], [], ['Jo']), new FoundRecords(new FoundRecord(MailPersonalData::ADDRESS, $this->theirs->id(), FoundBy::User)), $this->context());
        $this->em->flush();
        $this->em->clear();

        self::assertSame('[erased] '.str_repeat('ž', InboundAddress::MAX_LABEL - 9), $this->em->find(InboundAddress::class, $this->theirs->id())?->label());
    }

    public function testErasureAnswersForEveryRecordFindFound(): void
    {
        $this->message('jana.novakova@example.com', 'Order 17');
        $this->message('petr.example@example.com', 'Ask Jana Nováková');
        $this->em->flush();
        $found = $this->source()->find($this->jana());

        $outcome = $this->source()->erase($this->jana(), $found, $this->context());

        self::assertSame(
            array_map(static fn (FoundRecord $record): string => $record->record.' '.$record->id, $found->all()),
            array_map(static fn (RecordErasure $record): string => $record->record.' '.$record->id, $outcome->records),
        );
    }

    /**
     * @param list<string> $retained the messages a record the law requires to keep holds
     */
    private function source(array $retained = []): MailPersonalData
    {
        return new MailPersonalData($this->em, self::getContainer()->get(RecordValues::class), self::getContainer()->get(PersonalValues::class), self::getContainer()->get(Retention::class), $this->directory(), [new readonly class($retained) implements RetainedMessages {
            /**
             * @param list<string> $ids
             */
            public function __construct(private array $ids)
            {
            }

            public function retained(array $messageIds): array
            {
                return array_values(array_intersect($messageIds, $this->ids));
            }
        }]);
    }

    private function context(): ErasureContext
    {
        return new ErasureContext(Id::generate(), $this->clock->now());
    }

    private function jana(): DataSubject
    {
        return new DataSubject([Id::generate()], [$this->userId], ['jana.novakova@example.com'], ['Jana Nováková']);
    }

    private function one(FoundRecords $found, string $id): ?FoundRecord
    {
        foreach ($found->all() as $record) {
            if ($record->id === $id) {
                return $record;
            }
        }

        return null;
    }

    private function directory(): string
    {
        return self::getContainer()->getParameter('app.inbound_mail_dir');
    }

    private function address(?string $owner, string $label): InboundAddress
    {
        $address = new InboundAddress('test_purpose', $owner, $label, hash('sha256', Id::generate()), null, $this->clock->now());
        $this->em->persist($address);

        return $address;
    }

    private function message(?string $from, string $subject, ?string $raw = 'Subject: test', ?string $rawKey = null, ?\DateTimeImmutable $sentAt = null): MailMessage
    {
        $id = Id::generate();
        if (null !== $raw) {
            $rawKey = self::getContainer()->get(InboundFiles::class)->store($id, $raw);
        }
        $message = new MailMessage($id, $this->other, InboundChannel::Webhook, hash('sha256', $id), $rawKey ?? $id.'.eml', hash('sha256', (string) $raw), \strlen((string) $raw), null, null, [], $from, $subject, $sentAt, $this->clock->now(), 'unknown', null);
        $this->em->persist($message);

        return $message;
    }
}
