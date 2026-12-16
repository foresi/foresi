<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Tests\Inbox\Integration\Privacy;

use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use Foresi\Inbox\Domain\InboxItem;
use Foresi\Inbox\Domain\ItemOutput;
use Foresi\Inbox\Domain\MatchBasis;
use Foresi\Inbox\Domain\Suggestion;
use Foresi\Inbox\Domain\SuggestionStep;
use Foresi\Inbox\Domain\ThreadKey;
use Foresi\Inbox\Integration\Privacy\InboxPersonalData;
use Foresi\Mail\Contract\MessageRetention;
use Foresi\Mail\Domain\InboundAddress;
use Foresi\Mail\Domain\InboundChannel;
use Foresi\Mail\Domain\MailMessage;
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
use Foresi\Tests\Support\Privacy\InMemoryPersonalDataExport;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Clock\Clock;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Clock\NativeClock;

/**
 * The inbox a person's request finds: the items of their contact, their
 * inbox and their address, the suggestions on them or by them or quoting
 * them, and the steps of those or whose input mentions them; and how their
 * erasure removes an item about the person and keeps the rest.
 */
final class InboxPersonalDataTest extends KernelTestCase
{
    private EntityManagerInterface $em;
    private MockClock $clock;
    private string $janaId;
    private string $janaUserId;
    private string $otherUserId;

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
        $this->janaId = Id::generate();
        $this->janaUserId = Id::generate();
        $this->otherUserId = Id::generate();
    }

    protected function tearDown(): void
    {
        Clock::set(new NativeClock());
        parent::tearDown();
    }

    public function testItFindsTheItemsByEachReason(): void
    {
        $matched = $this->item($this->otherUserId);
        $matched->match($this->janaId, Id::generate(), MatchBasis::Address);
        $matchedInHerInbox = $this->item($this->janaUserId);
        $matchedInHerInbox->match($this->janaId, null, MatchBasis::Manual);
        $inHerInbox = $this->item($this->janaUserId);
        $forwarded = $this->item($this->otherUserId, 'Jana.Novakova@Example.com');
        $this->item($this->otherUserId, 'petr.example@example.com');
        $companyOnly = $this->item($this->otherUserId);
        $companyOnly->match(Id::generate(), $this->janaId, MatchBasis::Domain);
        $this->em->flush();

        $found = $this->source()->find($this->jana());

        self::assertEquals([
            new FoundRecord(InboxPersonalData::ITEM, $matched->id(), FoundBy::Contact),
            new FoundRecord(InboxPersonalData::ITEM, $matchedInHerInbox->id(), FoundBy::Contact),
            new FoundRecord(InboxPersonalData::ITEM, $inHerInbox->id(), FoundBy::User),
            new FoundRecord(InboxPersonalData::ITEM, $forwarded->id(), FoundBy::EmailAddress),
        ], $this->sorted($found->all(), [$matched, $matchedInHerInbox, $inHerInbox, $forwarded]));
        self::assertCount(4, $found);
    }

    public function testItFindsTheSuggestionsAndStepsByEachReason(): void
    {
        $matched = $this->item($this->otherUserId);
        $matched->match($this->janaId, null, MatchBasis::Address);
        $ofMatched = $this->suggestion($matched);
        $forwarded = $this->item($this->otherUserId, 'jana.novakova@example.com');
        $ofForwarded = $this->suggestion($forwarded);
        $inHerInbox = $this->item($this->janaUserId);
        $ofHerInbox = $this->suggestion($inHerInbox);
        $other = $this->item($this->otherUserId);
        $proposed = $this->suggestion($other, proposedBy: $this->janaUserId);
        $rejected = $this->suggestion($other);
        $rejected->reject($this->janaUserId, null, $this->clock->now());
        $quoting = $this->suggestion($other, quote: 'Regards, Jana Nováková');
        $reasoned = $this->suggestion($other, rationale: 'jana.novakova@example.com asks for a call.');
        $rejectedWithReason = $this->suggestion($other);
        $rejectedWithReason->reject($this->otherUserId, 'JANA Nováková handles it herself', $this->clock->now());
        $withInputs = $this->suggestion($other, [['title' => 'Call Jana Nováková'], ['title' => 'Report'], ['title' => 'Draft']]);
        $withInputs->editStep(3, ['title' => 'Draft for jana.novakova@example.com']);
        $this->suggestion($other);
        $this->em->flush();

        $found = $this->source()->find($this->jana());

        self::assertCount(8, $found->of(InboxPersonalData::SUGGESTION));
        self::assertSame(FoundBy::User, $this->reason($found, InboxPersonalData::SUGGESTION, $ofHerInbox->id()));
        self::assertSame(FoundBy::Contact, $this->reason($found, InboxPersonalData::SUGGESTION, $ofMatched->id()));
        self::assertSame(FoundBy::EmailAddress, $this->reason($found, InboxPersonalData::SUGGESTION, $ofForwarded->id()));
        self::assertSame(FoundBy::User, $this->reason($found, InboxPersonalData::SUGGESTION, $proposed->id()));
        self::assertSame(FoundBy::User, $this->reason($found, InboxPersonalData::SUGGESTION, $rejected->id()));
        self::assertSame(FoundBy::Mention, $this->reason($found, InboxPersonalData::SUGGESTION, $quoting->id()));
        self::assertSame(FoundBy::Mention, $this->reason($found, InboxPersonalData::SUGGESTION, $reasoned->id()));
        self::assertSame(FoundBy::Mention, $this->reason($found, InboxPersonalData::SUGGESTION, $rejectedWithReason->id()));
        self::assertNull($this->reason($found, InboxPersonalData::SUGGESTION, $withInputs->id()));

        self::assertCount(10, $found->of(InboxPersonalData::STEP));
        self::assertSame(FoundBy::User, $this->reason($found, InboxPersonalData::STEP, $ofHerInbox->step(1)->id()));
        self::assertSame(FoundBy::Contact, $this->reason($found, InboxPersonalData::STEP, $ofMatched->step(1)->id()));
        self::assertSame(FoundBy::EmailAddress, $this->reason($found, InboxPersonalData::STEP, $ofForwarded->step(1)->id()));
        self::assertSame(FoundBy::User, $this->reason($found, InboxPersonalData::STEP, $proposed->step(1)->id()));
        self::assertSame(FoundBy::User, $this->reason($found, InboxPersonalData::STEP, $rejected->step(1)->id()));
        self::assertSame(FoundBy::Mention, $this->reason($found, InboxPersonalData::STEP, $quoting->step(1)->id()));
        self::assertSame(FoundBy::Mention, $this->reason($found, InboxPersonalData::STEP, $withInputs->step(1)->id()));
        self::assertNull($this->reason($found, InboxPersonalData::STEP, $withInputs->step(2)->id()));
        self::assertSame(FoundBy::Mention, $this->reason($found, InboxPersonalData::STEP, $withInputs->step(3)->id()));
    }

    public function testItFindsANameInAStepAsJsonEscapesItWhateverItsCase(): void
    {
        $item = $this->item($this->otherUserId);
        $written = $this->suggestion($item, [['name' => 'Call Šárka Wolfová today']]);
        $lowercase = $this->suggestion($item, [['name' => 'šárka wolfová']]);
        $this->suggestion($item, [['name' => 'Šárka Novotná']]);
        $this->em->flush();

        $found = $this->source()->find(new DataSubject([Id::generate()], [], [], ['Šárka Wolfová']));

        self::assertCount(2, $found);
        self::assertSame(FoundBy::Mention, $this->reason($found, InboxPersonalData::STEP, $written->step(1)->id()));
        self::assertSame(FoundBy::Mention, $this->reason($found, InboxPersonalData::STEP, $lowercase->step(1)->id()));
    }

    public function testItFindsNothingOfAnotherPerson(): void
    {
        $item = $this->item($this->otherUserId, 'petr.example@example.com');
        $item->match(Id::generate(), null, MatchBasis::Address);
        $this->suggestion($item, [['title' => 'Call Petr']]);
        $this->em->flush();

        self::assertTrue($this->source()->find(new DataSubject([Id::generate()], [Id::generate()], ['nobody@example.com'], ['Nobody Example']))->isEmpty());
        self::assertTrue($this->source()->find(new DataSubject([Id::generate()], []))->isEmpty());
    }

    public function testItExportsTheItemsSuggestionsAndSteps(): void
    {
        $item = $this->item($this->otherUserId, 'jana.novakova@example.com');
        $suggestion = $this->suggestion($item, [['title' => 'Call back']], quote: 'Please call me.');
        $this->suggestion($this->item($this->otherUserId), [['title' => 'Report']]);
        $this->em->flush();
        $export = new InMemoryPersonalDataExport();

        $this->source()->export($this->jana(), $this->source()->find($this->jana()), $export);

        self::assertSame([InboxPersonalData::ITEM, InboxPersonalData::SUGGESTION, InboxPersonalData::STEP], array_keys($export->records));
        self::assertSame([1, 1, 1], array_map(count(...), array_values($export->records)));
        self::assertSame('jana.novakova@example.com', $export->valuesOf(InboxPersonalData::ITEM, $item->id())['original_from'] ?? null);
        self::assertSame('Please call me.', $export->valuesOf(InboxPersonalData::SUGGESTION, $suggestion->id())['quote'] ?? null);
        self::assertSame(['title' => 'Call back'], $export->valuesOf(InboxPersonalData::STEP, $suggestion->step(1)->id())['proposed_input'] ?? null);
        self::assertSame([], $export->files);
    }

    public function testItFindsTheItemsOfTheMailsThePersonSent(): void
    {
        $sent = $this->item($this->otherUserId, mail: $this->mail('Jana.Novakova@Example.com'));
        $this->item($this->otherUserId, mail: $this->mail('petr.example@example.com'));
        $this->em->flush();

        $found = $this->source()->find(new DataSubject([Id::generate()], [], ['jana.novakova@example.com']));

        self::assertEquals([new FoundRecord(InboxPersonalData::ITEM, $sent->id(), FoundBy::EmailAddress)], $found->all());
    }

    public function testErasureRemovesAnItemAboutThePersonWithEverythingOnItAndReleasesItsMail(): void
    {
        $mail = $this->mail('jana.novakova@example.com');
        $matched = $this->item($this->otherUserId, mail: $mail);
        $matched->match($this->janaId, null, MatchBasis::Address);
        $suggestion = $this->suggestion($matched, [['title' => 'Call back'], ['title' => 'Report']]);
        $this->em->persist(new ItemOutput($matched, 'task', Id::generate(), $this->clock->now(), $this->otherUserId));
        $forwarded = $this->item($this->otherUserId, 'jana.novakova@example.com');
        $sent = $this->item($this->otherUserId, mail: $this->mail('jana.novakova@example.com'));
        $kept = $this->item($this->otherUserId, mail: $this->mail('petr.example@example.com'));
        $this->suggestion($kept);
        $this->em->flush();
        $found = $this->source()->find($this->jana());

        $outcome = $this->source()->erase($this->jana(), $found, $this->context());
        $this->em->flush();
        $this->em->clear();

        self::assertCount(6, $outcome->records);
        foreach ($outcome->records as $record) {
            self::assertSame(ErasureResult::Deleted, $record->result, $record->record.' '.$record->id);
        }
        self::assertEqualsCanonicalizing(
            [$matched->id(), $forwarded->id(), $sent->id(), $suggestion->id(), $suggestion->step(1)->id(), $suggestion->step(2)->id()],
            array_map(static fn (RecordErasure $record): string => $record->id, $outcome->records),
        );
        foreach ([$matched, $forwarded, $sent] as $item) {
            self::assertNull($this->em->find(InboxItem::class, $item->id()));
        }
        self::assertNull($this->em->find(Suggestion::class, $suggestion->id()));
        self::assertNull($this->em->find(SuggestionStep::class, $suggestion->step(1)->id()));
        self::assertSame(0, $this->em->getRepository(ItemOutput::class)->count([]));
        self::assertNotNull($this->em->find(InboxItem::class, $kept->id()));
        self::assertSame(1, $this->em->getRepository(Suggestion::class)->count([]));
        self::assertEquals($this->clock->now(), $this->em->find(MailMessage::class, $mail->id())?->purgeAfter(), 'Mail\'s purge removes the mail and its raw file.');
        self::assertNull($this->em->find(MailMessage::class, $kept->mailMessageId())?->purgeAfter());
    }

    public function testErasureKeepsTheItemsInThePersonsInboxAndTheSuggestionsTheyDecided(): void
    {
        $inHerInbox = $this->item($this->janaUserId, mail: $this->mail('petr.example@example.com'));
        $ofHerInbox = $this->suggestion($inHerInbox, [['title' => 'Answer for Jana Nováková']], quote: 'Regards, Jana Nováková');
        $other = $this->item($this->otherUserId);
        $proposed = $this->suggestion($other, proposedBy: $this->janaUserId, rationale: 'JANA NOVÁKOVÁ knows the client.');
        $this->em->flush();
        $found = $this->source()->find($this->jana());

        $outcome = $this->source()->erase($this->jana(), $found, $this->context());
        $this->em->flush();
        $this->em->clear();

        foreach ($outcome->records as $record) {
            self::assertSame(ErasureResult::Erased, $record->result, $record->record.' '.$record->id);
        }
        self::assertCount(\count($found), $outcome->records);
        $item = $this->em->find(InboxItem::class, $inHerInbox->id());
        self::assertNotNull($item);
        self::assertSame($this->janaUserId, $item->ownerUserId());
        $suggestion = $this->em->find(Suggestion::class, $ofHerInbox->id());
        self::assertNotNull($suggestion);
        self::assertSame('Regards, [erased]', $suggestion->quote());
        self::assertSame(['title' => 'Answer for [erased]'], $suggestion->step(1)->proposedInput());
        $decided = $this->em->find(Suggestion::class, $proposed->id());
        self::assertSame('[erased] knows the client.', $decided?->rationale());
        self::assertNull($this->em->find(MailMessage::class, $inHerInbox->mailMessageId())?->purgeAfter());
    }

    public function testErasureTakesThePersonOutOfTheSuggestionsThatMentionThem(): void
    {
        $other = $this->item($this->otherUserId);
        $quoting = $this->suggestion($other, [['title' => 'Call Jana Nováková']], quote: 'Regards, Jana Nováková');
        $quoting->editStep(1, ['title' => 'Call jana.novakova@example.com']);
        $this->em->flush();

        $outcome = $this->source()->erase($this->jana(), $this->source()->find($this->jana()), $this->context());
        $this->em->flush();
        $this->em->clear();

        self::assertEqualsCanonicalizing([
            RecordErasure::erased(InboxPersonalData::SUGGESTION, $quoting->id()),
            RecordErasure::erased(InboxPersonalData::STEP, $quoting->step(1)->id()),
        ], $outcome->records);
        $stored = $this->em->find(Suggestion::class, $quoting->id());
        self::assertNotNull($stored);
        self::assertSame('Regards, [erased]', $stored->quote());
        self::assertSame(['title' => 'Call [erased]'], $stored->step(1)->proposedInput());
        self::assertSame(['title' => 'Call [erased]'], $stored->step(1)->finalInput());
        self::assertNotNull($this->em->find(InboxItem::class, $other->id()));
    }

    public function testErasureOfARecordThatIsGoneSaysItIsDeleted(): void
    {
        $gone = Id::generate();
        $quoting = $this->suggestion($this->item($this->otherUserId), quote: 'Regards, Jana Nováková');
        $this->em->flush();

        $outcome = $this->source()->erase($this->jana(), new FoundRecords(
            new FoundRecord(InboxPersonalData::SUGGESTION, $gone, FoundBy::Mention),
            new FoundRecord(InboxPersonalData::SUGGESTION, $quoting->id(), FoundBy::Mention),
        ), $this->context());

        self::assertEquals(new ErasureOutcome(
            RecordErasure::deleted(InboxPersonalData::SUGGESTION, $gone),
            RecordErasure::erased(InboxPersonalData::SUGGESTION, $quoting->id()),
        ), $outcome);
        self::assertSame('Regards, [erased]', $quoting->quote(), 'A record gone does not stop the erasure of the next.');
    }

    public function testErasureRemovesEveryItemThePersonSentHoweverManyThereAre(): void
    {
        $address = new InboundAddress('inbox', Id::generate(), 'Inbox', hash('sha256', Id::generate()), null, $this->clock->now());
        $this->em->persist($address);
        $found = [];
        for ($i = 0; $i < 501; ++$i) {
            $id = Id::generate();
            $mail = new MailMessage($id, $address, InboundChannel::Webhook, hash('sha256', $id), $id.'.eml', hash('sha256', $id), 1, null, null, [], 'jana.novakova@example.com', 'Order', null, $this->clock->now(), 'unknown', null);
            $this->em->persist($mail);
            $found[] = new FoundRecord(InboxPersonalData::ITEM, $this->item($this->otherUserId, mail: $mail)->id(), FoundBy::EmailAddress);
        }
        $this->em->flush();
        $this->em->clear();

        $outcome = $this->source()->erase($this->jana(), new FoundRecords(...$found), $this->context());
        $this->em->flush();

        self::assertSame(array_fill(0, 501, ErasureResult::Deleted), array_map(static fn (RecordErasure $record): ErasureResult => $record->result, $outcome->records));
        self::assertSame(0, $this->em->getRepository(InboxItem::class)->count([]));
    }

    private function source(): InboxPersonalData
    {
        return new InboxPersonalData($this->em, self::getContainer()->get(RecordValues::class), self::getContainer()->get(PersonalValues::class), self::getContainer()->get(MessageRetention::class));
    }

    private function context(): ErasureContext
    {
        return new ErasureContext(Id::generate(), $this->clock->now());
    }

    private function mail(string $from): MailMessage
    {
        $address = new InboundAddress('inbox', Id::generate(), 'Inbox', hash('sha256', Id::generate()), null, $this->clock->now());
        $id = Id::generate();
        $mail = new MailMessage($id, $address, InboundChannel::Webhook, hash('sha256', $id), $id.'.eml', hash('sha256', $id), 1, null, null, [], $from, 'Order', null, $this->clock->now(), 'unknown', null);
        $this->em->persist($address);
        $this->em->persist($mail);

        return $mail;
    }

    private function jana(): DataSubject
    {
        return new DataSubject([$this->janaId], [$this->janaUserId], ['jana.novakova@example.com'], ['Jana Nováková']);
    }

    private function item(string $owner, ?string $originalFrom = null, ?MailMessage $mail = null): InboxItem
    {
        $id = Id::generate();
        $item = new InboxItem($id, $mail?->id() ?? Id::generate(), $owner, $this->clock->now(), null !== $originalFrom, $originalFrom, ThreadKey::of([], null, null, $id), null);
        $this->em->persist($item);

        return $item;
    }

    /**
     * @param list<array<string, string>> $inputs
     */
    private function suggestion(InboxItem $item, array $inputs = [['title' => 'Follow up']], ?string $proposedBy = null, string $quote = 'Thanks.', string $rationale = 'A reply is due.'): Suggestion
    {
        $suggestion = new Suggestion(
            Id::generate(),
            $item,
            array_map(static fn (array $input): array => ['operation' => 'inbox.actions.create_task', 'input' => $input], $inputs),
            $rationale,
            $quote,
            0,
            $proposedBy ?? $this->otherUserId,
            Id::generate(),
            'Test agent',
            $this->clock->now(),
        );
        $this->em->persist($suggestion);

        return $suggestion;
    }

    private function reason(FoundRecords $found, string $record, string $id): ?FoundBy
    {
        foreach ($found->of($record) as $one) {
            if ($one->id === $id) {
                return $one->by;
            }
        }

        return null;
    }

    /**
     * @param list<FoundRecord> $records
     * @param list<InboxItem>   $order
     *
     * @return list<FoundRecord>
     */
    private function sorted(array $records, array $order): array
    {
        $position = array_flip(array_map(static fn (InboxItem $item): string => $item->id(), $order));
        usort($records, static fn (FoundRecord $a, FoundRecord $b): int => ($position[$a->id] ?? \PHP_INT_MAX) <=> ($position[$b->id] ?? \PHP_INT_MAX));

        return $records;
    }
}
