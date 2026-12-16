<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Tests\Privacy\Domain;

use Foresi\Privacy\Domain\Deadline;
use Foresi\Privacy\Domain\ExportState;
use Foresi\Privacy\Domain\PrivacyRequest;
use Foresi\Privacy\Domain\RequestKind;
use Foresi\Privacy\Domain\RequestRuleBroken;
use Foresi\Privacy\Domain\RequestState;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The rules of a request of a person about their data: its deadline one
 * calendar month after it came, extended by at most two more, and its export.
 */
final class PrivacyRequestTest extends TestCase
{
    private const string PARTY = '0193a000-0000-7000-8000-000000000001';
    private const string OWNER = '0193a000-0000-7000-8000-0000000000aa';

    /**
     * @return iterable<string, array{string, int, string}>
     */
    public static function deadlines(): iterable
    {
        yield 'a month later' => ['2026-12-15', 0, '2027-01-15'];
        yield 'the end of February' => ['2027-01-31', 0, '2027-02-28'];
        yield 'the end of February in a leap year' => ['2028-01-31', 0, '2028-02-29'];
        yield 'the 30th of a short month' => ['2027-03-31', 0, '2027-04-30'];
        yield 'over the year' => ['2026-12-31', 0, '2027-01-31'];
        yield 'extended by one' => ['2027-01-31', 1, '2027-03-31'];
        yield 'extended by two' => ['2026-11-30', 2, '2027-02-28'];
    }

    #[DataProvider('deadlines')]
    public function testTheDeadlineIsOneCalendarMonthClampedToTheEndOfTheMonth(string $received, int $extension, string $due): void
    {
        self::assertSame($due, Deadline::of(new \DateTimeImmutable($received), $extension)->format('Y-m-d'));
    }

    public function testANewRequestIsOpenAndDueAMonthAfterItCame(): void
    {
        $request = $this->request('2027-01-31 15:30', '2027-02-02 09:00');

        self::assertSame(RequestKind::Erasure, $request->kind());
        self::assertSame(RequestState::Open, $request->state());
        self::assertTrue($request->isOpen());
        self::assertSame('2027-01-31 00:00', $request->receivedOn()->format('Y-m-d H:i'));
        self::assertSame('2027-02-28', $request->dueOn()->format('Y-m-d'));
        self::assertSame(self::PARTY, $request->partyId());
        self::assertNull($request->userId());
        self::assertSame(self::OWNER, $request->handledBy());
        self::assertSame(ExportState::None, $request->exportState());
        self::assertSame(0, $request->extensionMonths());
        self::assertFalse($request->isOverdue(new \DateTimeImmutable('2027-02-28')));
        self::assertTrue($request->isOverdue(new \DateTimeImmutable('2027-03-01')));
    }

    public function testARequestIsAboutAContactOrAUser(): void
    {
        $this->expectBroken('subject_required', 'partyId', static fn (): PrivacyRequest => new PrivacyRequest(RequestKind::Access, null, null, new \DateTimeImmutable('2026-12-01'), null, new \DateTimeImmutable('2026-12-15')));
        $request = new PrivacyRequest(RequestKind::Access, null, self::OWNER, new \DateTimeImmutable('2026-12-15'), null, new \DateTimeImmutable('2026-12-15 08:00'));
        self::assertSame(self::OWNER, $request->userId());
    }

    public function testARequestCannotComeAfterToday(): void
    {
        $this->expectBroken('received_in_future', 'receivedOn', fn (): PrivacyRequest => $this->request('2026-12-16', '2026-12-15 23:59'));
    }

    public function testTheDeadlineIsExtendedByAtMostTwoMonthsWithAReason(): void
    {
        $request = $this->request('2027-01-31', '2027-02-01');

        $this->expectBroken('extension_months', 'months', static fn () => $request->extend(0, 'Many records.'));
        $this->expectBroken('extension_too_long', 'months', static fn () => $request->extend(3, 'Many records.'));
        $this->expectBroken('extension_reason_required', 'reason', static fn () => $request->extend(1, '  '));
        $request->extend(1, ' Many records. ');
        self::assertSame('2027-03-31', $request->dueOn()->format('Y-m-d'));
        self::assertSame('Many records.', $request->extensionReason());
        $this->expectBroken('extension_too_long', 'months', static fn () => $request->extend(2, 'More.'));
        $request->extend(1, 'Even more records.');
        self::assertSame(2, $request->extensionMonths());
        self::assertSame('2027-04-30', $request->dueOn()->format('Y-m-d'));
        self::assertSame("Many records.\nEven more records.", $request->extensionReason(), 'Each reason is kept.');
    }

    public function testAClosedRequestCannotChange(): void
    {
        $request = $this->request('2026-12-01', '2026-12-02');
        $closer = '0193a000-0000-7000-8000-0000000000bb';

        $request->close('  Sent the export on 3 December.  ', $closer, new \DateTimeImmutable('2026-12-03 10:00'));

        self::assertSame(RequestState::Closed, $request->state());
        self::assertSame('Sent the export on 3 December.', $request->closingNote());
        self::assertSame('2026-12-03 10:00', $request->closedAt()?->format('Y-m-d H:i'));
        self::assertSame($closer, $request->handledBy());
        self::assertFalse($request->isOverdue(new \DateTimeImmutable('2027-06-01')), 'A closed request is never overdue.');
        $this->expectBroken('closed', null, static fn () => $request->close(null, $closer, new \DateTimeImmutable('2026-12-04')));
        $this->expectBroken('closed', null, static fn () => $request->extend(1, 'Late.'));
        $this->expectBroken('closed', null, static fn () => $request->startExport(new \DateTimeImmutable('2026-12-04')));
    }

    public function testAnEmptyClosingNoteIsNone(): void
    {
        $request = $this->request('2026-12-01', '2026-12-02');
        $request->close('   ', null, new \DateTimeImmutable('2026-12-03'));

        self::assertNull($request->closingNote());
    }

    public function testAnExportIsGeneratedOnceAtATimeAndKeptSevenDays(): void
    {
        $request = $this->request('2026-12-01', '2026-12-02');
        $now = new \DateTimeImmutable('2026-12-02 10:00');

        $request->startExport($now);
        self::assertSame(ExportState::Generating, $request->exportState());
        self::assertTrue($request->isGenerating($now->modify('+59 minutes')));
        $this->expectBroken('export_generating', null, static fn () => $request->startExport($now->modify('+59 minutes')));
        self::assertFalse($request->isGenerating($now->modify('+60 minutes')), 'A generation that never ended does not block another.');
        $request->startExport($now->modify('+60 minutes'));

        $request->exportReady('key-1', $now->modify('+61 minutes'));
        self::assertSame(ExportState::Ready, $request->exportState());
        self::assertSame('key-1', $request->exportFileKey());
        self::assertSame('2026-12-02 11:01', $request->exportReadyAt()?->format('Y-m-d H:i'));
        self::assertSame('2026-12-09 11:01', $request->exportExpiresAt()?->format('Y-m-d H:i'));
        self::assertFalse($request->isGenerating($now));

        $request->startExport($now->modify('+2 hours'));
        $request->exportFailed();
        self::assertSame(ExportState::Ready, $request->exportState(), 'A failure keeps the export that is ready.');
        self::assertSame('key-1', $request->exportFileKey());

        $request->exportExpired();
        self::assertSame(ExportState::None, $request->exportState());
        self::assertNull($request->exportFileKey());
        self::assertNull($request->exportReadyAt());
        self::assertNull($request->exportExpiresAt());

        $request->startExport($now->modify('+3 hours'));
        $request->exportFailed();
        self::assertSame(ExportState::Failed, $request->exportState());
    }

    public function testARequestForErasureErasesOnceAndStaysOpen(): void
    {
        $request = $this->request('2026-12-01', '2026-12-02');
        $eraser = '0193a000-0000-7000-8000-0000000000cc';

        $request->assertErasable();
        $request->erased($eraser, new \DateTimeImmutable('2026-12-03 10:00'));

        self::assertSame('2026-12-03 10:00', $request->erasedAt()?->format('Y-m-d H:i'));
        self::assertSame($eraser, $request->erasedBy());
        self::assertSame($eraser, $request->handledBy());
        self::assertTrue($request->isOpen());
        $this->expectBroken('already_erased', null, static fn () => $request->erased($eraser, new \DateTimeImmutable('2026-12-04')));
    }

    public function testOnlyAnOpenRequestForErasureErases(): void
    {
        $access = new PrivacyRequest(RequestKind::Access, self::PARTY, null, new \DateTimeImmutable('2026-12-01'), self::OWNER, new \DateTimeImmutable('2026-12-02'));
        $this->expectBroken('not_an_erasure', null, $access->assertErasable(...));
        $this->expectBroken('not_an_erasure', null, static fn () => $access->erased(null, new \DateTimeImmutable('2026-12-03')));
        self::assertNull($access->erasedAt());

        $closed = $this->request('2026-12-01', '2026-12-02');
        $closed->close(null, null, new \DateTimeImmutable('2026-12-03'));
        $this->expectBroken('closed', null, $closed->assertErasable(...));

        $unknown = $this->request('2026-12-01', '2026-12-02');
        $unknown->erased(null, new \DateTimeImmutable('2026-12-03'));
        self::assertSame(self::OWNER, $unknown->handledBy(), 'Without an owner, the one who recorded it stays.');
        self::assertNull($unknown->erasedBy());
    }

    private function request(string $received, string $now): PrivacyRequest
    {
        return new PrivacyRequest(RequestKind::Erasure, self::PARTY, null, new \DateTimeImmutable($received), self::OWNER, new \DateTimeImmutable($now));
    }

    private function expectBroken(string $reason, ?string $field, callable $action): void
    {
        try {
            $action();
            self::fail(sprintf('The rule "%s" is not broken.', $reason));
        } catch (RequestRuleBroken $broken) {
            self::assertSame($reason, $broken->reason);
            self::assertSame($field, $broken->field);
        }
    }
}
