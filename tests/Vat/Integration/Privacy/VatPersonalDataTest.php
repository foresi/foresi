<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Tests\Vat\Integration\Privacy;

use Foresi\Privacy\Contract\RecordValues;
use Foresi\Shared\Contract\Privacy\DataSubject;
use Foresi\Shared\Contract\Privacy\ErasureContext;
use Foresi\Shared\Contract\Privacy\FoundBy;
use Foresi\Shared\Contract\Privacy\FoundRecord;
use Foresi\Shared\Contract\Privacy\FoundRecords;
use Foresi\Shared\Domain\Id;
use Foresi\Tests\Support\Privacy\InMemoryPersonalDataExport;
use Foresi\Tests\Vat\Support\VatTestCase;
use Foresi\Vat\Domain\PaymentAssignment;
use Foresi\Vat\Domain\PeriodEntry;
use Foresi\Vat\Integration\Privacy\VatPersonalData;

/**
 * The VAT records of a person: the periods their user settled, the tax
 * payments their user assigned, and the notes that mention them.
 */
final class VatPersonalDataTest extends VatTestCase
{
    public function testFindsWhatTheUserSettledAndAssigned(): void
    {
        $userId = $this->member->user()->id();
        $this->entry('2026-10', $userId, 'Filed');
        $this->entry('2026-09', $this->owner->user()->id(), 'Filed');
        $this->entry('2026-08', null, null);
        $this->em->persist(new PaymentAssignment('movement-1', '2026-10', $this->clock->now(), $userId));
        $this->em->persist(new PaymentAssignment('movement-2', null, $this->clock->now(), $this->owner->user()->id()));
        $this->em->flush();

        $found = $this->source()->find(new DataSubject([], [$userId]));

        self::assertSame([['vat_payment_assignment', 'movement-1', 'user'], ['vat_period_entry', '2026-10', 'user']], $this->listed($found));
    }

    public function testFindsTheNotesThatMentionThePerson(): void
    {
        $this->entry('2026-10', $this->owner->user()->id(), 'Filed by Jana Example');
        $this->entry('2026-09', $this->owner->user()->id(), 'Sent to JANA@example.com');
        $this->entry('2026-08', $this->owner->user()->id(), 'Filed');
        $this->entry('2026-07', $this->owner->user()->id(), 'Filed by Jana_Example');
        $this->em->flush();

        $found = $this->source()->find(new DataSubject([Id::generate()], [], ['jana@example.com'], ['Jana Example']));

        self::assertSame([['vat_period_entry', '2026-09', 'mention'], ['vat_period_entry', '2026-10', 'mention']], $this->listed($found));
    }

    public function testASettledPeriodFoundByTheUserIsNotFoundAgainByItsNote(): void
    {
        $userId = $this->member->user()->id();
        $this->entry('2026-10', $userId, 'Filed by Jana Example');
        $this->em->flush();

        $found = $this->source()->find(new DataSubject([], [$userId], [], ['Jana Example']));

        self::assertSame([['vat_period_entry', '2026-10', 'user']], $this->listed($found));
    }

    public function testFindsNothingOfOtherPeople(): void
    {
        $this->entry('2026-10', $this->owner->user()->id(), 'Filed');
        $this->em->persist(new PaymentAssignment('movement-1', '2026-10', $this->clock->now(), $this->owner->user()->id()));
        $this->em->flush();

        self::assertTrue($this->source()->find(new DataSubject([Id::generate()], [$this->member->user()->id()], ['jana@example.com'], ['Jana Example']))->isEmpty());
    }

    public function testExportsTheFoundRecords(): void
    {
        $userId = $this->member->user()->id();
        $this->entry('2026-10', $userId, 'Filed');
        $this->entry('2026-09', $this->owner->user()->id(), 'Filed');
        $this->em->persist(new PaymentAssignment('movement-1', '2026-10', $this->clock->now(), $userId));
        $this->em->persist(new PaymentAssignment('movement-2', '2026-09', $this->clock->now(), $this->owner->user()->id()));
        $this->em->flush();
        $this->em->clear();
        $subject = new DataSubject([], [$userId]);
        $export = new InMemoryPersonalDataExport();

        $this->source()->export($subject, $this->source()->find($subject), $export);

        self::assertSame(['vat_period_entry' => ['2026-10'], 'vat_payment_assignment' => ['movement-1']], array_map(array_keys(...), $export->records));
        $entry = $export->valuesOf('vat_period_entry', '2026-10');
        self::assertIsArray($entry);
        self::assertSame(['2026-10', $userId, 'Filed'], [$entry['period_key'], $entry['settled_by'], $entry['settled_note']]);
        self::assertSame(['movement-1', $userId, '2026-10'], [$export->valuesOf('vat_payment_assignment', 'movement-1')['movement_id'] ?? null, $export->valuesOf('vat_payment_assignment', 'movement-1')['assigned_by'] ?? null, $export->valuesOf('vat_payment_assignment', 'movement-1')['period_key'] ?? null]);
        self::assertSame([], $export->files);
    }

    public function testExportsOnlyTheRecordsGiven(): void
    {
        $this->entry('2026-10', $this->owner->user()->id(), 'Filed');
        $this->entry('2026-09', $this->owner->user()->id(), 'Filed');
        $this->em->flush();
        $export = new InMemoryPersonalDataExport();

        $this->source()->export(new DataSubject([], [$this->owner->user()->id()]), new FoundRecords(new FoundRecord('vat_period_entry', '2026-09', FoundBy::User)), $export);

        self::assertSame(['vat_period_entry' => ['2026-09']], array_map(array_keys(...), $export->records));
    }

    public function testErasureComesLater(): void
    {
        $this->expectException(\LogicException::class);
        $this->expectExceptionMessageIsOrContains('Erasure of personal data comes in a later release.');

        $this->source()->erase(new DataSubject([], [$this->member->user()->id()]), new FoundRecords(), new ErasureContext(Id::generate(), $this->clock->now()));
    }

    private function entry(string $key, ?string $by, ?string $note): void
    {
        $entry = new PeriodEntry($key);
        if (null === $by) {
            $entry->enterReturnAmount(\Foresi\Shared\Domain\Money::of('100.00', \Foresi\Shared\Domain\Currency::of('CZK')));
        } else {
            $entry->settle($this->clock->now(), $by, $note);
        }
        $this->em->persist($entry);
    }

    private function source(): VatPersonalData
    {
        return new VatPersonalData($this->em, self::getContainer()->get(RecordValues::class));
    }

    /**
     * @return list<array{string, string, string}>
     */
    private function listed(FoundRecords $found): array
    {
        $records = array_map(static fn (FoundRecord $record): array => [$record->record, $record->id, $record->by->value], $found->all());
        sort($records);

        return $records;
    }
}
