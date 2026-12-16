<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Tests\Privacy\Application;

use Foresi\Privacy\Application\Erasure\ErasurePlan;
use Foresi\Privacy\Application\Erasure\ModuleErasure;
use Foresi\Privacy\Domain\ErasedRecord;
use Foresi\Privacy\Domain\HistoryErasure;
use Foresi\Shared\Contract\Privacy\ErasureResult;
use Foresi\Shared\Contract\Privacy\FoundBy;
use Foresi\Shared\Contract\Privacy\FoundRecord;
use Foresi\Shared\Contract\Privacy\RecordErasure;
use PHPUnit\Framework\TestCase;

/**
 * The plan of an erasure sums up what each module does with its records.
 */
final class ErasurePlanTest extends TestCase
{
    public function testAModuleCountsEachKindOfRecordByResultInTheOrderOfTheKinds(): void
    {
        $module = new ModuleErasure('invoicing', [
            RecordErasure::retained('invoice', 'i1', 'Tax records', null),
            RecordErasure::erased('recurring_invoice', 'r1'),
            RecordErasure::retained('invoice', 'i2', 'Tax records', null),
            RecordErasure::kept('firm_mail_server', 's1'),
            RecordErasure::deleted('contact_invoicing_defaults', 'd1'),
        ]);

        self::assertSame([
            'contact_invoicing_defaults' => ['deleted' => 1],
            'firm_mail_server' => ['kept' => 1],
            'invoice' => ['retained' => 2],
            'recurring_invoice' => ['erased' => 1],
        ], $module->counts());
        self::assertSame(['i1', 'i2'], array_map(static fn (RecordErasure $record): string => $record->id, $module->with(ErasureResult::Retained)));
    }

    public function testThePlanSumsTheModules(): void
    {
        $plan = new ErasurePlan('request', [
            new ModuleErasure('invoicing', [RecordErasure::retained('invoice', 'i1', 'Tax records', null), RecordErasure::erased('recurring_invoice', 'r1')], [], [new FoundRecord('firm_mail_server', 's1', FoundBy::EmailAddress, 'smtp', true)]),
            new ModuleErasure('banking', [RecordErasure::retained('bank_movement', 'b1', 'Bank records', null)], [new FoundRecord('bank_movement', 'b2', FoundBy::Mention)]),
        ]);

        self::assertFalse($plan->isDone());
        self::assertSame(1, $plan->count(ErasureResult::Erased));
        self::assertSame(2, $plan->count(ErasureResult::Retained));
        self::assertSame(0, $plan->count(ErasureResult::Kept));
        self::assertSame([['invoicing', 'i1'], ['banking', 'b1']], array_map(static fn (array $retained): array => [$retained[0], $retained[1]->id], $plan->retained()));
        self::assertSame(1, $plan->choiceCount());
        self::assertSame(1, $plan->mentionCount());
        self::assertSame(0, $plan->historyEntries, 'No history entry is redacted unless the erasure says so.');
    }

    public function testTheRecordOfARedactedEntryNamesItsFieldsAndMayHaveNoActor(): void
    {
        $at = new \DateTimeImmutable('2026-12-16 10:00');
        $stored = new HistoryErasure('request', 'entry', \Foresi\Party\Domain\Party::class, 'p1', ['displayName'], $at, null);

        self::assertSame(['request', 'entry', \Foresi\Party\Domain\Party::class, 'p1', ['displayName'], $at, null], [$stored->requestId(), $stored->auditEntryId(), $stored->entityClass(), $stored->entityId(), $stored->fields(), $stored->erasedAt(), $stored->erasedBy()]);
        $this->expectException(\DomainException::class);
        new HistoryErasure('request', 'entry', \Foresi\Party\Domain\Party::class, 'p1', [], $at, 'user');
    }

    public function testTheLedgerKeepsTheLegalBasisToItsColumnInCharacters(): void
    {
        $basis = 'Č'.str_repeat('č', 299);

        $stored = ErasedRecord::of('request', 'invoicing', RecordErasure::retained('invoice', 'i1', $basis, null), new \DateTimeImmutable('2026-12-16 10:00'));

        self::assertSame('Č'.str_repeat('č', 254), $stored->legalBasis());
        self::assertEquals(RecordErasure::retained('invoice', 'i1', 'Č'.str_repeat('č', 254), null), $stored->toErasure());
        self::assertEquals(RecordErasure::kept('firm_mail_server', 's1'), ErasedRecord::of('request', 'invoicing', RecordErasure::kept('firm_mail_server', 's1'), new \DateTimeImmutable('2026-12-16 10:00'))->toErasure());
    }
}
