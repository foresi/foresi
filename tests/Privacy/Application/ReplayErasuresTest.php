<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Tests\Privacy\Application;

use Foresi\Country\CountryBundle;
use Foresi\Party\Domain\Address;
use Foresi\Party\Domain\LegalEntity;
use Foresi\Party\Domain\Party;
use Foresi\Party\Domain\RegistrationNumber;
use Foresi\Party\Domain\VatStatus;
use Foresi\Privacy\Application\Erasure\Erasures;
use Foresi\Privacy\Application\Erasure\Ledger\LedgerLine;
use Foresi\Privacy\Application\Erasure\ReplayErasures;
use Foresi\Privacy\Domain\ErasedRecord;
use Foresi\Privacy\Domain\ErasureRun;
use Foresi\Privacy\Domain\ErasureRunKind;
use Foresi\Privacy\Domain\HistoryErasure;
use Foresi\Privacy\Domain\PrivacyRequest;
use Foresi\Shared\Contract\Privacy\ErasureResult;
use Foresi\Tests\Privacy\Fixtures\FixtureLetter;
use Foresi\Tests\Privacy\Fixtures\FixtureLetterState;
use Foresi\Tests\Privacy\Fixtures\InMemoryErasureLedger;
use Foresi\Tests\Privacy\Support\PrivacyTestCase;

/**
 * Every erasure is kept in the ledger file the backup carries, and app:upgrade
 * applies again those a restored database lacks (ADR 0064). A restore is a
 * transaction rolled back: the database is as before the erasure, the ledger
 * file is not.
 */
final class ReplayErasuresTest extends PrivacyTestCase
{
    protected function tearDown(): void
    {
        $this->letters()->byCountry = false;
        parent::tearDown();
    }

    public function testAnErasureKeepsALineOfIdsInTheLedgerAndARunInTheDatabase(): void
    {
        $letter = $this->letter('Dear Jana Example.', $this->jana->id());
        $request = $this->request('erasure');

        $this->erasures()->erase($request->id());

        self::assertCount(1, $this->ledger()->json);
        $json = $this->ledger()->json[0];
        self::assertStringNotContainsString('Jana', $json, 'The ledger holds ids only.');
        self::assertStringNotContainsString('example.com', $json);
        $line = LedgerLine::fromJson($json);
        self::assertSame($request->id(), $line->requestId);
        self::assertSame(ErasureRunKind::Request, $line->kind);
        self::assertEquals(new \DateTimeImmutable('2026-12-15 10:00:00'), $line->at);
        self::assertSame($this->owner->user()->id(), $line->by);
        self::assertSame([$this->jana->id()], $line->partyIds);
        self::assertSame([], $line->userIds);
        self::assertSame([], $line->deletions);
        self::assertSame([['record' => 'letter', 'id' => $letter->id, 'by' => 'contact', 'deletable' => false]], $line->found['tests']);
        $run = $this->em->find(ErasureRun::class, $line->id);
        self::assertInstanceOf(ErasureRun::class, $run);
        self::assertSame($request->id(), $run->requestId());
        self::assertSame(ErasureRunKind::Request, $run->kind());
        self::assertSame([$this->jana->id()], $run->partyIds());
        self::assertSame([], $run->userIds());
        self::assertEquals(new \DateTimeImmutable('2026-12-15 10:00:00'), $run->ranAt());
        self::assertNull($run->replayedAt());
        self::assertNull($this->step()->run(), 'Nothing is applied again when the database has every run.');
    }

    public function testThePlanKeepsNothing(): void
    {
        $this->letter('Dear Jana Example.', $this->jana->id());

        $this->erasures()->plan($this->request('erasure')->id());

        self::assertSame([], $this->ledger()->json);
        self::assertSame([], $this->em->getRepository(ErasureRun::class)->findAll());
    }

    public function testAnErasureTheLedgerCannotKeepIsStoredAllTheSame(): void
    {
        $this->letter('Dear Jana Example.', $this->jana->id());
        $request = $this->request('erasure');
        $this->ledger()->failing = true;

        $this->erasures()->erase($request->id());

        self::assertSame([], $this->ledger()->json);
        self::assertNotNull($this->requestOf($request->id())?->erasedAt());
    }

    public function testAnErasureSinceTheBackupIsAppliedAgainAfterARestoreAndOnlyOnce(): void
    {
        $letter = $this->letter('Dear Jana Example.', $this->jana->id())->id;
        $request = $this->request('erasure')->id();
        $this->restoredAfter(fn (): \Foresi\Privacy\Application\Erasure\ErasurePlan => $this->erasures()->erase($request));
        self::assertSame('Dear Jana Example.', $this->letterOf($letter)->body, 'The restored database is from before the erasure.');
        self::assertNull($this->requestOf($request)?->erasedAt());
        $this->clock->modify('2026-12-20 08:00');

        $done = $this->step()->run();

        self::assertSame('Applied again 1 erasures of personal data from the erasure ledger, which the database lacked.', $done);
        self::assertSame('Dear [erased].', $this->letterOf($letter)->body);
        $restored = $this->requestOf($request);
        self::assertEquals(new \DateTimeImmutable('2026-12-15 10:00:00'), $restored?->erasedAt(), 'The request was erased when the owner confirmed it.');
        self::assertSame($this->owner->user()->id(), $restored?->erasedBy());
        $erased = $this->em->getRepository(ErasedRecord::class)->findBy(['requestId' => $request, 'module' => 'tests']);
        self::assertCount(1, $erased);
        self::assertSame(ErasureResult::Erased, $erased[0]->toErasure()->result);
        $history = $this->em->getRepository(HistoryErasure::class)->findBy(['requestId' => $request]);
        self::assertNotSame([], $history, 'The history of the restored letter is redacted again.');
        $runs = $this->em->getRepository(ErasureRun::class)->findAll();
        self::assertCount(1, $runs);
        self::assertSame(LedgerLine::fromJson($this->ledger()->json[0])->id, $runs[0]->id());
        self::assertEquals(new \DateTimeImmutable('2026-12-15 10:00:00'), $runs[0]->ranAt());
        self::assertEquals(new \DateTimeImmutable('2026-12-20 08:00:00'), $runs[0]->replayedAt());
        self::assertCount(1, $this->ledger()->json, 'Applying again adds no line.');
        self::assertNull($this->step()->run());
    }

    public function testTheRecordsTheOwnerChoseToDeleteAreDeletedAgain(): void
    {
        $inUse = $this->letter('Jana Example is in use.', $this->jana->id());
        $inUse->state = FixtureLetterState::InUse;
        $this->em->flush();
        $id = $inUse->id;
        $request = $this->request('erasure')->id();
        $this->restoredAfter(fn (): \Foresi\Privacy\Application\Erasure\ErasurePlan => $this->erasures()->erase($request, ['letter:'.$id]));
        self::assertNotNull($this->em->find(FixtureLetter::class, $id));

        $this->step()->run();

        $this->em->clear();
        self::assertNull($this->em->find(FixtureLetter::class, $id));
    }

    public function testTheRestrictionOfTheContactIsAppliedAgain(): void
    {
        $this->czechFirm();
        $this->letters()->byCountry = true;
        $this->sent();
        $request = $this->request('erasure')->id();
        $this->restoredAfter(fn (): \Foresi\Privacy\Application\Erasure\ErasurePlan => $this->erasures()->erase($request));
        self::assertFalse($this->janaNow()->isRestricted(new \DateTimeImmutable('2026-12-15')));

        $this->step()->run();

        $jana = $this->janaNow();
        self::assertTrue($jana->isRestricted(new \DateTimeImmutable('2026-12-15')));
        self::assertEquals(new \DateTimeImmutable('2036-12-31'), $jana->restrictedUntil());
    }

    public function testARequestRecordedSinceTheBackupStillErasesItsPersonAndEndsTheirRetention(): void
    {
        $this->czechFirm();
        $this->letters()->byCountry = true;
        $sent = $this->sent();
        $unsent = $this->letter('Dear Jana Example.', $this->jana->id())->id;
        $request = '';
        $this->restoredAfter(function () use (&$request): void {
            $request = $this->request('erasure')->id();
            $this->erasures()->erase($request);
        });
        self::assertNull($this->requestOf($request));

        self::assertNotNull($this->step()->run());

        self::assertSame('Dear [erased].', $this->letterOf($unsent)->body);
        self::assertSame('Jana Example', $this->letterOf($sent)->sender->displayName, 'Retained to the end of its period.');
        self::assertNull($this->requestOf($request), 'The request itself is not made up again.');
        self::assertCount(2, $this->em->getRepository(ErasedRecord::class)->findBy(['requestId' => $request, 'module' => 'tests']));
        self::assertTrue($this->janaNow()->isRestricted(new \DateTimeImmutable('2026-12-15')));

        $this->clock->modify('2037-01-01 03:00');
        self::assertSame(1, $this->erasures()->eraseEndedRetention(new \DateTimeImmutable('2037-01-01')), 'The person of the last run is erased when the period ends.');
        self::assertSame('[erased]', $this->letterOf($sent)->sender->displayName);
        $line = LedgerLine::fromJson($this->ledger()->json[1]);
        self::assertSame(ErasureRunKind::RetentionEnd, $line->kind);
        self::assertSame([$this->jana->id()], $line->partyIds);
        self::assertNull($line->by);
    }

    public function testTheEndOfARetentionSinceTheBackupIsAppliedAgain(): void
    {
        $this->czechFirm();
        $this->letters()->byCountry = true;
        $sent = $this->sent();
        $this->erasures()->erase($this->request('erasure')->id());
        $this->clock->modify('2037-01-01 03:00');
        $this->restoredAfter(fn (): int => $this->erasures()->eraseEndedRetention(new \DateTimeImmutable('2037-01-01')));
        self::assertSame('Jana Example', $this->letterOf($sent)->sender->displayName);
        self::assertCount(2, $this->ledger()->json);

        $done = $this->step()->run();

        self::assertSame('Applied again 1 erasures of personal data from the erasure ledger, which the database lacked.', $done);
        self::assertSame('[erased]', $this->letterOf($sent)->sender->displayName);
        $runs = $this->em->getRepository(ErasureRun::class)->findBy([], ['ranAt' => 'ASC']);
        self::assertSame([ErasureRunKind::Request, ErasureRunKind::RetentionEnd], array_map(static fn (ErasureRun $run): ErasureRunKind => $run->kind(), $runs));
    }

    public function testAnErasedLetterGoneFromTheRestoredDatabaseCountsAsDeleted(): void
    {
        $request = $this->request('erasure')->id();
        $this->restoredAfter(function () use ($request): void {
            $this->letter('Dear Jana Example.', $this->jana->id());
            $this->erasures()->erase($request);
        });

        $this->step()->run();

        $erased = $this->em->getRepository(ErasedRecord::class)->findBy(['requestId' => $request, 'module' => 'tests']);
        self::assertCount(1, $erased);
        self::assertSame(ErasureResult::Deleted, $erased[0]->toErasure()->result);
    }

    public function testTheStepIsNamedForPrivacy(): void
    {
        self::assertSame('privacy-erasure-replay', $this->step()->name());
    }

    /**
     * Runs the work, then restores the database as it was before: the
     * ledger keeps what the work added to it.
     */
    private function restoredAfter(\Closure $work): void
    {
        $connection = $this->em->getConnection();
        $connection->beginTransaction();
        try {
            $work();
        } finally {
            $connection->rollBack();
            $this->em->clear();
        }
    }

    private function czechFirm(): void
    {
        if (!class_exists(CountryBundle::class)) {
            self::markTestSkipped('The periods are those of the rules of the Country module.');
        }
        $this->em->persist(new LegalEntity('Example Firm', new RegistrationNumber('CZ', '12345679'), null, new Address('Example Street 1', 'Example City', '100 00', 'CZ'), VatStatus::NotRegistered, ''));
        $this->em->flush();
    }

    private function sent(): string
    {
        $sent = $this->letter('Sent to Jana Example.', $this->jana->id());
        $sent->state = FixtureLetterState::Sent;
        $this->em->flush();

        return $sent->id;
    }

    private function letterOf(string $id): FixtureLetter
    {
        $this->em->clear();
        $letter = $this->em->find(FixtureLetter::class, $id);
        self::assertInstanceOf(FixtureLetter::class, $letter);

        return $letter;
    }

    private function requestOf(string $id): ?PrivacyRequest
    {
        $this->em->clear();

        return $this->em->find(PrivacyRequest::class, $id);
    }

    private function janaNow(): Party
    {
        $this->em->clear();
        $party = $this->em->find(Party::class, $this->jana->id());
        self::assertInstanceOf(Party::class, $party);

        return $party;
    }

    private function ledger(): InMemoryErasureLedger
    {
        $ledger = self::getContainer()->get(InMemoryErasureLedger::class); // @phpstan-ignore symfonyContainer.serviceNotFound (registered in the test environment only, and PHPStan reads the dev container)
        self::assertInstanceOf(InMemoryErasureLedger::class, $ledger);

        return $ledger;
    }

    private function step(): ReplayErasures
    {
        return self::getContainer()->get(ReplayErasures::class);
    }

    private function erasures(): Erasures
    {
        return self::getContainer()->get(Erasures::class);
    }
}
