<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Tests\Inbox\Integration\Privacy;

use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use Foresi\Inbox\Domain\InboxItem;
use Foresi\Inbox\Domain\MatchBasis;
use Foresi\Inbox\Domain\Suggestion;
use Foresi\Inbox\Domain\ThreadKey;
use Foresi\Inbox\Integration\Privacy\InboxPersonalData;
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
 * The inbox a person's request finds: the items of their contact, their
 * inbox and their address, the suggestions on them or by them or quoting
 * them, and the steps of those or whose input mentions them.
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

    public function testErasureComesLater(): void
    {
        $this->expectException(\LogicException::class);
        $this->expectExceptionMessageIsOrContains('Erasure of personal data comes in a later release.');

        $this->source()->erase($this->jana(), new FoundRecords(), new ErasureContext(Id::generate(), $this->clock->now()));
    }

    private function source(): InboxPersonalData
    {
        return new InboxPersonalData($this->em, self::getContainer()->get(RecordValues::class));
    }

    private function jana(): DataSubject
    {
        return new DataSubject([$this->janaId], [$this->janaUserId], ['jana.novakova@example.com'], ['Jana Nováková']);
    }

    private function item(string $owner, ?string $originalFrom = null): InboxItem
    {
        $id = Id::generate();
        $item = new InboxItem($id, Id::generate(), $owner, $this->clock->now(), null !== $originalFrom, $originalFrom, ThreadKey::of([], null, null, $id), null);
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
