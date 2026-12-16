<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Tests\Privacy\Application;

use Foresi\Audit\Application\AuditCorrelation;
use Foresi\Audit\Domain\AuditEntry;
use Foresi\Events\Infrastructure\Dbal\EventLogTable;
use Foresi\Privacy\Application\Api\CloseRequestInput;
use Foresi\Privacy\Application\Erasure\ErasurePlan;
use Foresi\Privacy\Application\Erasure\Erasures;
use Foresi\Privacy\Application\Erasure\ModuleErasure;
use Foresi\Privacy\Application\PrivacyRefused;
use Foresi\Privacy\Domain\ErasedRecord;
use Foresi\Privacy\Domain\HistoryErasure;
use Foresi\Privacy\Domain\PrivacyRequest;
use Foresi\Shared\Contract\Privacy\FoundBy;
use Foresi\Shared\Contract\Privacy\FoundRecord;
use Foresi\Shared\Contract\Privacy\RecordErasure;
use Foresi\Shared\Contract\RefusalKind;
use Foresi\Tests\Privacy\Fixtures\FixtureLetter;
use Foresi\Tests\Privacy\Fixtures\FixtureLetterSource;
use Foresi\Tests\Privacy\Fixtures\FixtureLetterState;
use Foresi\Tests\Privacy\Support\PrivacyTestCase;
use Symfony\Component\Filesystem\Filesystem;

final class ErasuresTest extends PrivacyTestCase
{
    private string $copies;

    protected function setUp(): void
    {
        parent::setUp();
        $this->copies = sys_get_temp_dir().'/foresi-privacy-erasure-'.bin2hex(random_bytes(4));
        new Filesystem()->mkdir($this->copies);
    }

    protected function tearDown(): void
    {
        new Filesystem()->remove($this->copies);
        parent::tearDown();
    }

    public function testThePlanShowsWhatErasingDoesAndChangesNothing(): void
    {
        [$draft, $sent, $mention] = $this->letters3();
        $request = $this->request('erasure');

        $plan = $this->erasures()->plan($request->id());

        $letters = $this->module($plan, 'tests');
        self::assertEquals([
            RecordErasure::erased(FixtureLetterSource::RECORD, $draft),
            RecordErasure::retained(FixtureLetterSource::RECORD, $sent, FixtureLetterSource::KEPT_ON, null),
            RecordErasure::erased(FixtureLetterSource::RECORD, $mention),
        ], $this->sorted($letters->records, [$draft, $sent, $mention]));
        self::assertEquals([new FoundRecord(FixtureLetterSource::RECORD, $mention, FoundBy::Mention)], $letters->mentions);
        self::assertFalse($plan->isDone());
        self::assertSame(1, $plan->mentionCount());
        self::assertContains('party', array_map(static fn (ModuleErasure $module): string => $module->module, $plan->modules), 'Every installed module erases too.');

        $this->em->clear();
        self::assertSame('Dear Jana Example.', $this->letterOf($draft)->body);
        self::assertFileExists($this->copies.'/draft.txt');
        self::assertSame('Jana Example', $this->party()?->displayName());
        self::assertNull($this->stored($request)->erasedAt());
        self::assertSame([], $this->em->getRepository(ErasedRecord::class)->findAll());
        self::assertSame(0, $this->erasedEvents());
    }

    public function testErasingErasesEveryModuleRecordsWhatItDidAndDeletesFilesAfterwards(): void
    {
        [$draft, $sent, $mention] = $this->letters3();
        $request = $this->request('erasure');

        $done = $this->erasures()->erase($request->id());

        self::assertTrue($done->isDone());
        $this->em->clear();
        self::assertSame('Dear [erased].', $this->letterOf($draft)->body);
        self::assertSame('[erased]', $this->letterOf($draft)->sender->displayName);
        self::assertNull($this->letterOf($draft)->copyPath);
        self::assertFileDoesNotExist($this->copies.'/draft.txt');
        self::assertSame('Sent to Jana Example.', $this->letterOf($sent)->body, 'A retained record stays unchanged.');
        self::assertFileExists($this->copies.'/sent.txt');
        self::assertSame('Ask [erased] about it.', $this->letterOf($mention)->body);
        self::assertSame('Jana Example', $this->letterOf($mention)->sender->displayName, 'A mere mention leaves the rest.');

        $stored = $this->stored($request);
        self::assertSame('2026-12-15T10:00:00+00:00', $stored->erasedAt()?->format(\DATE_ATOM));
        self::assertSame($this->owner->user()->id(), $stored->erasedBy());
        self::assertTrue($stored->isOpen(), 'The owner answers the person and closes it.');

        $again = $this->erasures()->plan($request->id());
        self::assertTrue($again->isDone());
        self::assertSame($this->module($done, 'tests')->counts(), $this->module($again, 'tests')->counts());
        self::assertSame(['letter' => ['erased' => 2, 'retained' => 1]], $this->module($again, 'tests')->counts());
        self::assertSame([], $this->module($again, 'tests')->mentions, 'What was mentioned is not kept.');
        self::assertCount(1, array_filter($again->retained(), static fn (array $retained): bool => $sent === $retained[1]->id));
        self::assertSame(1, $this->erasedEvents());
        $event = $this->em->getConnection()->fetchOne('SELECT '.EventLogTable::DATA.' FROM '.EventLogTable::LOG.' WHERE '.EventLogTable::NAME.' = ?', ['privacy.subject.erased']);
        self::assertIsString($event);
        self::assertSame(['request_id' => $request->id(), 'party_ids' => [$this->jana->id()], 'user_ids' => []], json_decode($event, true, flags: \JSON_THROW_ON_ERROR));

        $this->assertRefused('already_erased', fn (): ErasurePlan => $this->erasures()->erase($request->id()));
    }

    public function testErasingRedactsTheHistoryOfWhatItErasedAndLeavesWhatTheLawKeeps(): void
    {
        [$draft, $sent, $mention] = $this->letters3();
        $kept = $this->letter('Template signed by Jana Example.', $this->jana->id());
        $kept->state = FixtureLetterState::InUse;
        $this->em->flush();
        $request = $this->request('erasure');
        $before = $this->history($draft);

        $plan = $this->erasures()->plan($request->id());

        self::assertGreaterThan(0, $plan->historyEntries);
        self::assertSame($before, $this->history($draft), 'The plan changes no history.');
        self::assertSame(0, $this->em->getRepository(HistoryErasure::class)->count([]));

        $done = $this->erasures()->erase($request->id());

        $created = $this->history($draft)[0];
        self::assertSame('created', $created['action']);
        self::assertSame([null, 'Dear [erased].'], $created['changes']['body'], 'Free text loses the names.');
        self::assertSame([null, '[erased]'], $created['changes']['sender.displayName']);
        self::assertSame([null, '[erased]'], $created['changes']['sender.address.street'], 'A record about the person loses every identifying value.');
        self::assertSame([null, 'CZ'], $created['changes']['sender.address.countryCode'], 'What is not personal data stays.');
        self::assertSame([null, $this->jana->id()], $created['changes']['partyId'], 'Links stay.');
        $erasure = array_values(array_filter($this->history($draft), static fn (array $entry): bool => 'updated' === $entry['action']));
        self::assertCount(1, $erasure, 'The erasure is one step of the history.');
        self::assertSame(['Dear [erased].', 'Dear [erased].'], $erasure[0]['changes']['body'], 'The entry the erasure wrote loses the old values too.');
        self::assertSame(Erasures::CORRELATION.$request->id(), $erasure[0]['correlation']);

        self::assertSame([null, 'Sent to Jana Example.'], $this->history($sent)[0]['changes']['body'], 'The history of a retained record stays whole.');
        self::assertSame([null, 'Template signed by Jana Example.'], $this->history($kept->id)[0]['changes']['body'], 'And of a record kept by choice.');

        $mentioned = $this->history($mention)[0]['changes'];
        self::assertSame([null, 'Ask [erased] about it.'], $mentioned['body']);
        self::assertSame([null, '[erased]'], $mentioned['sender.displayName'], 'A mention loses the names wherever they are.');
        self::assertSame([null, '1 Example Street'], $mentioned['sender.address.street'], 'A record that only mentions the person keeps the rest.');

        $ledger = $this->em->getRepository(HistoryErasure::class)->findBy(['requestId' => $request->id()]);
        self::assertCount($done->historyEntries, $ledger);
        self::assertSame($plan->historyEntries, $done->historyEntries, 'The erasure redacts what the plan showed.');
        $ofDraft = array_values(array_filter($ledger, static fn (HistoryErasure $entry): bool => $draft === $entry->entityId() && $created['id'] === $entry->auditEntryId()));
        self::assertCount(1, $ofDraft);
        self::assertSame(['body', 'sender.displayName', 'sender.address.street'], $ofDraft[0]->fields());
        self::assertSame(FixtureLetter::class, $ofDraft[0]->entityClass());
        self::assertSame($this->owner->user()->id(), $ofDraft[0]->erasedBy());
        self::assertSame('2026-12-15T10:00:00+00:00', $ofDraft[0]->erasedAt()->format(\DATE_ATOM));
        self::assertNotContains($sent, array_map(static fn (HistoryErasure $entry): string => $entry->entityId(), $ledger));
        $stored = $this->em->getConnection()->fetchFirstColumn('SELECT fields FROM privacy_erasure');
        self::assertStringNotContainsString('Jana', implode(' ', array_filter($stored, \is_string(...))), 'The ledger holds no value.');

        self::assertSame($done->historyEntries, $this->erasures()->plan($request->id())->historyEntries);
    }

    public function testWhatAModuleDeletesBeyondWhatItFoundLosesItsHistoryAsAPartOfTheRecordAboutThePerson(): void
    {
        [$draft] = $this->letters3();
        $part = $this->letter('Plain notes.');
        $this->letters()->alsoDeleting = $part->id;
        $request = $this->request('erasure');

        try {
            self::getContainer()->get(AuditCorrelation::class)->within('import:outer', fn (): ErasurePlan => $this->erasures()->erase($request->id()));
        } finally {
            $this->letters()->alsoDeleting = null;
        }

        $created = $this->history($part->id)[0]['changes'];
        self::assertSame([null, '[erased]'], $created['sender.address.street'], 'Not found, so a part of a record about the person.');
        self::assertSame([null, 'Plain notes.'], $created['body']);
        $deleted = $this->history($part->id)[1];
        self::assertSame(['deleted', 'import:outer'], [$deleted['action'], $deleted['correlation']], 'An erasure inside another unit keeps its correlation.');
        self::assertSame(['[erased]', null], $deleted['changes']['sender.displayName']);
        self::assertSame('Dear [erased].', $this->letterOf($draft)->body, 'The draft is erased as before.');
    }

    public function testTheOwnerChoosesWhetherARecordTheFirmStillUsesGoes(): void
    {
        $kept = $this->letter('Template signed by Jana Example.', $this->jana->id());
        $kept->state = FixtureLetterState::InUse;
        $deleted = $this->letter('Another template of Jana Example.', $this->jana->id());
        $deleted->state = FixtureLetterState::InUse;
        $this->em->flush();
        $request = $this->request('erasure');

        $plan = $this->erasures()->plan($request->id());

        $letters = $this->module($plan, 'tests');
        self::assertEqualsCanonicalizing([$kept->id, $deleted->id], array_map(static fn (FoundRecord $found): string => $found->id, $letters->choices));
        self::assertSame(2, $plan->choiceCount());
        self::assertSame([], $letters->mentions);
        self::assertSame(['letter' => ['kept' => 2]], $letters->counts(), 'Kept unless the owner chooses.');

        $done = $this->erasures()->erase($request->id(), [FixtureLetterSource::RECORD.':'.$deleted->id]);

        self::assertEquals(['letter' => ['deleted' => 1, 'kept' => 1]], $this->module($done, 'tests')->counts());
        $this->em->clear();
        self::assertSame('Template signed by Jana Example.', $this->letterOf($kept->id)->body);
        self::assertNull($this->em->find(FixtureLetter::class, $deleted->id));
    }

    public function testOnlyAnOpenRequestForErasureOfAnOwnerErases(): void
    {
        $access = $this->request('access');
        $this->assertRefused('not_an_erasure', fn (): ErasurePlan => $this->erasures()->plan($access->id()));
        $this->assertRefused('not_an_erasure', fn (): ErasurePlan => $this->erasures()->erase($access->id()));

        $closed = $this->request('erasure');
        $this->writes()->close(new CloseRequestInput($closed->id()));
        $this->assertRefused('closed', fn (): ErasurePlan => $this->erasures()->erase($closed->id()));

        $this->assertRefused('not_found', fn (): ErasurePlan => $this->erasures()->plan('0193a000-0000-7000-8000-000000000999'), RefusalKind::NotFound);
        $open = $this->request('erasure');
        $this->signIn($this->member);
        $this->assertRefused('forbidden', fn (): ErasurePlan => $this->erasures()->erase($open->id()), RefusalKind::Forbidden);
    }

    public function testTheOwnerNamesEachRecordToDeleteByItsKindAndId(): void
    {
        $request = $this->request('erasure');
        foreach (['letter', 'letter:', ':0193a000-0000-7000-8000-000000000001'] as $delete) {
            $this->assertRefused('delete_invalid', fn (): ErasurePlan => $this->erasures()->erase($request->id(), [$delete]), RefusalKind::Invalid);
        }
        $access = $this->request('access');
        $this->assertRefused('not_an_erasure', fn (): ErasurePlan => $this->erasures()->erase($access->id(), ['letter']));

        self::assertTrue($this->erasures()->erase($request->id(), ['letter:an:id'])->isDone(), 'An id may hold a colon.');
    }

    public function testTheChoicesAndMentionsOfAModuleAreLists(): void
    {
        $this->letter('Ask jana example about it.', null, $this->member->user()->id());
        $template = $this->letter('Template signed by Jana Example.', $this->jana->id());
        $template->state = FixtureLetterState::InUse;
        $this->em->flush();

        $letters = $this->module($this->erasures()->plan($this->request('erasure')->id()), 'tests');

        self::assertSame([0], array_keys($letters->choices), 'A list, though the mention was found first.');
        self::assertSame([0], array_keys($letters->mentions));
        self::assertSame([$template->id], array_map(static fn (FoundRecord $found): string => $found->id, $letters->choices));
    }

    public function testAModuleThatDoesNotSayWhatItDidWithARecordStopsTheErasure(): void
    {
        [$draft] = $this->letters3();
        $request = $this->request('erasure');
        $this->letters()->forgetting = true;

        try {
            $this->erasures()->erase($request->id());
            self::fail('A record the module said nothing of stops the erasure.');
        } catch (\LogicException $exception) {
            self::assertStringContainsString('The personal data source of tests did not say what it did with the letter', $exception->getMessage());
        } finally {
            $this->letters()->forgetting = false;
        }

        $this->em->clear();
        self::assertSame('Dear Jana Example.', $this->letterOf($draft)->body);
        self::assertNull($this->stored($request)->erasedAt());
    }

    public function testWhatAModuleErasesBeyondWhatItFoundComesAfterIt(): void
    {
        [$draft, $sent, $mention] = $this->letters3();
        $this->letters()->erasingParts = true;

        try {
            $letters = $this->module($this->erasures()->plan($this->request('erasure')->id()), 'tests');
        } finally {
            $this->letters()->erasingParts = false;
        }

        self::assertSame([0, 1, 2, 3], array_keys($letters->records));
        self::assertEquals(RecordErasure::deleted('letter_part', $letters->records[0]->id), $letters->records[3]);
        self::assertEqualsCanonicalizing([$draft, $sent, $mention], array_map(static fn (RecordErasure $record): string => $record->id, \array_slice($letters->records, 0, 3)));
    }

    public function testAFailingModuleLeavesEveryRecordAsItWas(): void
    {
        [$draft] = $this->letters3();
        $request = $this->request('erasure');
        $this->letters()->failing = true;

        try {
            $this->erasures()->erase($request->id());
            self::fail('The erasure went on without a module.');
        } catch (\RuntimeException $failure) {
            self::assertSame('The letters cannot be read.', $failure->getMessage());
        } finally {
            $this->letters()->failing = false;
        }

        $this->em->clear();
        self::assertSame('Dear Jana Example.', $this->letterOf($draft)->body);
        self::assertSame('Jana Example', $this->party()?->displayName());
        self::assertNull($this->stored($request)->erasedAt());
        self::assertFileExists($this->copies.'/draft.txt');
    }

    /**
     * @return array{string, string, string} a draft to Jana with a copy, a letter sent to her, a member's note that names her
     */
    private function letters3(): array
    {
        file_put_contents($this->copies.'/draft.txt', 'draft');
        file_put_contents($this->copies.'/sent.txt', 'sent');
        $draft = $this->letter('Dear Jana Example.', $this->jana->id(), null, $this->copies.'/draft.txt');
        $sent = $this->letter('Sent to Jana Example.', $this->jana->id(), null, $this->copies.'/sent.txt');
        $sent->state = FixtureLetterState::Sent;
        $mention = $this->letter('Ask jana example about it.', null, $this->member->user()->id());
        $this->em->flush();

        return [$draft->id, $sent->id, $mention->id];
    }

    /**
     * @return list<array{id: string, action: string, changes: array<string, array<mixed>>, correlation: string|null}> oldest first
     */
    private function history(string $entityId): array
    {
        $this->em->clear();

        return array_map(static fn (AuditEntry $entry): array => [
            'id' => $entry->id(),
            'action' => $entry->action()->value,
            'changes' => $entry->changes(),
            'correlation' => $entry->correlationId(),
        ], $this->em->getRepository(AuditEntry::class)->findBy(['entityId' => $entityId], ['occurredAt' => 'ASC', 'action' => 'ASC']));
    }

    private function module(ErasurePlan $plan, string $id): ModuleErasure
    {
        foreach ($plan->modules as $module) {
            if ($id === $module->module) {
                return $module;
            }
        }
        self::fail(\sprintf('The module %s erases nothing.', $id));
    }

    /**
     * @param list<RecordErasure> $records
     * @param list<string>        $order
     *
     * @return list<RecordErasure>
     */
    private function sorted(array $records, array $order): array
    {
        usort($records, static fn (RecordErasure $a, RecordErasure $b): int => array_search($a->id, $order, true) <=> array_search($b->id, $order, true));

        return $records;
    }

    private function letterOf(string $id): FixtureLetter
    {
        $letter = $this->em->find(FixtureLetter::class, $id);
        self::assertInstanceOf(FixtureLetter::class, $letter);

        return $letter;
    }

    private function party(): ?\Foresi\Party\Domain\Party
    {
        return $this->em->find(\Foresi\Party\Domain\Party::class, $this->jana->id());
    }

    private function stored(PrivacyRequest $request): PrivacyRequest
    {
        $stored = $this->em->find(PrivacyRequest::class, $request->id());
        self::assertInstanceOf(PrivacyRequest::class, $stored);

        return $stored;
    }

    private function erasedEvents(): int
    {
        $count = $this->em->getConnection()->fetchOne('SELECT COUNT(*) FROM '.EventLogTable::LOG.' WHERE '.EventLogTable::NAME.' = ?', ['privacy.subject.erased']);
        self::assertIsNumeric($count);

        return (int) $count;
    }

    private function erasures(): Erasures
    {
        return self::getContainer()->get(Erasures::class);
    }

    private function assertRefused(string $reason, callable $action, RefusalKind $kind = RefusalKind::Conflict): void
    {
        try {
            $action();
            self::fail(\sprintf('Not refused for "%s".', $reason));
        } catch (PrivacyRefused $refused) {
            self::assertSame($reason, $refused->reason());
            self::assertSame($kind, $refused->kind());
        }
    }
}
