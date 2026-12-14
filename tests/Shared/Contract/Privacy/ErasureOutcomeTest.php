<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Tests\Shared\Contract\Privacy;

use Foresi\Shared\Contract\Privacy\ErasureOutcome;
use Foresi\Shared\Contract\Privacy\ErasureResult;
use Foresi\Shared\Contract\Privacy\RecordErasure;
use PHPUnit\Framework\TestCase;

final class ErasureOutcomeTest extends TestCase
{
    public function testSaysWhatHappenedToEachRecord(): void
    {
        $until = new \DateTimeImmutable('2036-12-31');
        $retained = RecordErasure::retained('invoice', 'i1', 'a legal basis the module names', $until);
        $outcome = new ErasureOutcome(RecordErasure::erased('contact', 'p1'), $retained, RecordErasure::deleted('task', 't1'));

        self::assertSame([ErasureResult::Erased, ErasureResult::Retained, ErasureResult::Deleted], array_map(static fn (RecordErasure $record): ErasureResult => $record->result, $outcome->records));
        self::assertSame([$retained], $outcome->retained());
        self::assertSame($until, $retained->retainedUntil);
        self::assertSame('a legal basis the module names', $retained->legalBasis);
        self::assertNull($outcome->records[0]->retainedUntil);
        self::assertNull($outcome->records[0]->legalBasis);
    }

    public function testARetainedRecordMayNotKnowItsEndYet(): void
    {
        self::assertNull(RecordErasure::retained('invoice', 'i1', 'a legal basis', null)->retainedUntil);
    }

    public function testARetainedRecordNamesItsLegalBasis(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        RecordErasure::retained('invoice', 'i1', ' ', null);
    }
}
