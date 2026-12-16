<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Tests\Mail\Integration\Privacy;

use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use Foresi\Mail\Application\InboundFiles;
use Foresi\Mail\Domain\InboundAddress;
use Foresi\Mail\Domain\InboundChannel;
use Foresi\Mail\Domain\MailMessage;
use Foresi\Mail\Integration\Privacy\MailPersonalData;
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

/**
 * The mail a person's request finds: the messages they sent or whose subject
 * names them, with their raw files, and their own inbound addresses.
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

    public function testErasureComesLater(): void
    {
        $this->expectException(\LogicException::class);
        $this->expectExceptionMessageIsOrContains('Erasure of personal data comes in a later release.');

        $this->source()->erase($this->jana(), new FoundRecords(), new ErasureContext(Id::generate(), $this->clock->now()));
    }

    private function source(): MailPersonalData
    {
        return new MailPersonalData($this->em, self::getContainer()->get(RecordValues::class), $this->directory());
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

    private function message(?string $from, string $subject, ?string $raw = 'Subject: test', ?string $rawKey = null): MailMessage
    {
        $id = Id::generate();
        if (null !== $raw) {
            $rawKey = self::getContainer()->get(InboundFiles::class)->store($id, $raw);
        }
        $message = new MailMessage($id, $this->other, InboundChannel::Webhook, hash('sha256', $id), $rawKey ?? $id.'.eml', hash('sha256', (string) $raw), \strlen((string) $raw), null, null, [], $from, $subject, null, $this->clock->now(), 'unknown', null);
        $this->em->persist($message);

        return $message;
    }
}
