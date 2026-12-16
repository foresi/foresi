<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Tests\Vat\Integration\Privacy;

use Foresi\Country\CountryBundle;
use Foresi\Country\Integration\Privacy\CzechRepublic\CzechRetentionRules;
use Foresi\Privacy\Contract\RecordValues;
use Foresi\Privacy\Contract\RetainedDocument;
use Foresi\Privacy\Contract\Retention;
use Foresi\Shared\Contract\Privacy\DataSubject;
use Foresi\Shared\Contract\Privacy\ErasureContext;
use Foresi\Shared\Contract\Privacy\ErasureOutcome;
use Foresi\Shared\Contract\Privacy\FoundBy;
use Foresi\Shared\Contract\Privacy\FoundRecord;
use Foresi\Shared\Contract\Privacy\FoundRecords;
use Foresi\Shared\Contract\Privacy\RecordErasure;
use Foresi\Shared\Domain\Currency;
use Foresi\Shared\Domain\Id;
use Foresi\Shared\Domain\Money;
use Foresi\Tests\Support\Privacy\InMemoryPersonalDataExport;
use Foresi\Tests\Vat\Support\VatTestCase;
use Foresi\Vat\Domain\PaymentAssignment;
use Foresi\Vat\Domain\PeriodEntry;
use Foresi\Vat\Integration\Privacy\VatPersonalData;

/**
 * The VAT records of a person: the periods their user settled, the tax
 * payments their user assigned, and the notes that mention them. The test
 * firm is Czech: what it keeps is kept 10 years from the end of the year of
 * the record.
 */
final class VatPersonalDataTest extends VatTestCase
{
    /** @var list<array{string, string, RetainedDocument, ?\DateTimeImmutable}> what the source retained, by kind, id, document and date */
    private array $retainedAs = [];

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

    public function testErasureKeepsTheSettledPeriodsAndTheAssignedPaymentsUnchangedToTheEndOfTheirPeriod(): void
    {
        if (!class_exists(CountryBundle::class)) {
            self::markTestSkipped('The periods are those of the rules of the Country module.');
        }
        $userId = $this->member->user()->id();
        $this->entry('2026-10', $userId, 'Filed by Jana Example');
        $this->entry('2025-Q4', $userId, 'Filed');
        $this->entry('2025-Q1', $userId, 'Filed');
        $this->entry('2025-Q2', $userId, 'Filed');
        $this->entry('2025-Q3', $userId, 'Filed');
        $this->entry('2026-09', $this->owner->user()->id(), 'Sent to jana@example.com');
        $this->em->persist(new PaymentAssignment('movement-1', '2025-12', $this->clock->now(), $userId));
        $this->em->persist(new PaymentAssignment('movement-2', null, new \DateTimeImmutable('2025-12-31 23:00:00'), $userId));
        $this->em->flush();
        $subject = new DataSubject([Id::generate()], [$userId], ['jana@example.com'], ['Jana Example']);
        $found = $this->source()->find($subject);
        $before = $this->rows();
        $this->em->clear();
        $context = new ErasureContext(Id::generate(), $this->clock->now());

        $outcome = $this->erase($subject, $found, $context);

        $retained = array_map(static fn (RecordErasure $record): array => [$record->record, $record->id, $record->legalBasis, $record->retainedUntil?->format('Y-m-d')], $outcome->retained());
        sort($retained);
        $basis = CzechRetentionRules::LEGAL_BASIS;
        self::assertSame([
            ['vat_payment_assignment', 'movement-1', $basis, '2035-12-31'],
            ['vat_payment_assignment', 'movement-2', $basis, '2035-12-31'],
            ['vat_period_entry', '2025-Q1', $basis, '2035-12-31'],
            ['vat_period_entry', '2025-Q2', $basis, '2035-12-31'],
            ['vat_period_entry', '2025-Q3', $basis, '2035-12-31'],
            ['vat_period_entry', '2025-Q4', $basis, '2035-12-31'],
            ['vat_period_entry', '2026-09', $basis, '2036-12-31'],
            ['vat_period_entry', '2026-10', $basis, '2036-12-31'],
        ], $retained);
        self::assertCount(8, $outcome->records);
        $dated = array_map(static fn (array $call): array => [$call[0], $call[1], $call[2], $call[3]?->format('Y-m-d H:i')], $this->retainedAs);
        sort($dated);
        self::assertSame([
            ['vat_payment_assignment', 'movement-1', RetainedDocument::TaxRecord, '2025-12-31 00:00'],
            ['vat_payment_assignment', 'movement-2', RetainedDocument::TaxRecord, '2025-12-31 23:00'],
            ['vat_period_entry', '2025-Q1', RetainedDocument::TaxRecord, '2025-03-31 00:00'],
            ['vat_period_entry', '2025-Q2', RetainedDocument::TaxRecord, '2025-06-30 00:00'],
            ['vat_period_entry', '2025-Q3', RetainedDocument::TaxRecord, '2025-09-30 00:00'],
            ['vat_period_entry', '2025-Q4', RetainedDocument::TaxRecord, '2025-12-31 00:00'],
            ['vat_period_entry', '2026-09', RetainedDocument::TaxRecord, '2026-09-30 00:00'],
            ['vat_period_entry', '2026-10', RetainedDocument::TaxRecord, '2026-10-31 00:00'],
        ], $dated, 'A period and the payment of one by the last day of the period, a payment of none by the day it was assigned.');
        self::assertSame($before, $this->rows());
        self::assertSame([], $context->workAfterwards());
    }

    public function testWhenTheirPeriodEndsTheNoteIsErasedAndTheAmountsStay(): void
    {
        $userId = $this->member->user()->id();
        $this->entry('2025-10', $userId, 'Filed by Jana Example');
        $this->entry('2025-09', $userId, null);
        $entry = new PeriodEntry('2025-08');
        $entry->enterReturnAmount(Money::of('1200.00', Currency::of('CZK')));
        $entry->settle(new \DateTimeImmutable('2025-09-20 10:00:00'), $userId, 'Sent to jana@example.com');
        $this->em->persist($entry);
        $this->entry('2025-07', $userId, 'Filed by Jana Example');
        $this->em->persist(new PaymentAssignment('movement-1', '2025-10', $this->clock->now(), $userId));
        $this->em->flush();
        $before = $this->rows();
        $this->em->clear();
        $found = new FoundRecords(
            new FoundRecord('vat_period_entry', '2025-10', FoundBy::Contact),
            new FoundRecord('vat_period_entry', '2025-09', FoundBy::Contact),
            new FoundRecord('vat_period_entry', '2025-08', FoundBy::Contact),
            new FoundRecord('vat_payment_assignment', 'movement-1', FoundBy::Contact),
            new FoundRecord('vat_period_entry', '2024-12', FoundBy::Contact),
        );
        $context = new ErasureContext(Id::generate(), new \DateTimeImmutable('2036-01-01 03:00:00'), retentionEnded: true);

        $outcome = $this->erase(new DataSubject([], [$userId]), $found, $context);

        self::assertEquals([
            RecordErasure::erased('vat_period_entry', '2025-10'),
            RecordErasure::erased('vat_period_entry', '2025-09'),
            RecordErasure::erased('vat_period_entry', '2025-08'),
            RecordErasure::erased('vat_payment_assignment', 'movement-1'),
            RecordErasure::deleted('vat_period_entry', '2024-12'),
        ], $outcome->records);
        self::assertSame([], $this->retainedAs);
        [$entries, $assignments] = $this->rows();
        $byKey = array_column($entries, null, 'period_key');
        self::assertSame(['[erased]', $userId], [$byKey['2025-10']['settled_note'], $byKey['2025-10']['settled_by']], 'The user stays, a former user Identity keeps.');
        self::assertNull($byKey['2025-09']['settled_note'], 'A missing note stays missing.');
        self::assertSame(['[erased]', 120000], [$byKey['2025-08']['settled_note'], $byKey['2025-08']['return_amount_minor']], 'The amount of the return stays.');
        self::assertSame($before[0][0], $byKey['2025-07'], 'A period not given stays as it was.');
        self::assertSame($before[1], $assignments, 'An assigned payment holds nothing of the person but the user.');
    }

    public function testRefusesARecordItNeverKeeps(): void
    {
        $this->expectException(\LogicException::class);
        $this->expectExceptionMessageIsOrContains('VAT keeps no record "vat_settings".');

        $this->source()->erase(new DataSubject([], [$this->member->user()->id()]), new FoundRecords(new FoundRecord('vat_settings', '1', FoundBy::Contact)), new ErasureContext(Id::generate(), $this->clock->now()));
    }

    private function erase(DataSubject $subject, FoundRecords $found, ErasureContext $context): ErasureOutcome
    {
        return $this->em->wrapInTransaction(function () use ($subject, $found, $context): ErasureOutcome {
            $outcome = $this->source()->erase($subject, $found, $context);
            $this->em->flush();

            return $outcome;
        });
    }

    /**
     * @return array{list<array<string, mixed>>, list<array<string, mixed>>} the period entries and the payment assignments
     */
    private function rows(): array
    {
        $connection = $this->em->getConnection();

        return [$connection->fetchAllAssociative('SELECT * FROM vat_period_entry ORDER BY period_key'), $connection->fetchAllAssociative('SELECT * FROM vat_payment_assignment ORDER BY movement_id')];
    }

    private function entry(string $key, ?string $by, ?string $note): void
    {
        $entry = new PeriodEntry($key);
        if (null === $by) {
            $entry->enterReturnAmount(Money::of('100.00', Currency::of('CZK')));
        } else {
            $entry->settle($this->clock->now(), $by, $note);
        }
        $this->em->persist($entry);
    }

    private function source(): VatPersonalData
    {
        return new VatPersonalData($this->em, self::getContainer()->get(RecordValues::class), $this->recordingRetention());
    }

    /**
     * Foresi's retention, recording what the source asked of it.
     */
    private function recordingRetention(): Retention
    {
        $retention = self::getContainer()->get(Retention::class);
        $record = function (string $record, string $id, RetainedDocument $document, ?\DateTimeImmutable $dated): void {
            $this->retainedAs[] = [$record, $id, $document, $dated];
        };

        return new readonly class($retention, $record) implements Retention {
            /**
             * @param \Closure(string, string, RetainedDocument, ?\DateTimeImmutable): void $record
             */
            public function __construct(private Retention $retention, private \Closure $record)
            {
            }

            public function retained(string $record, string $id, RetainedDocument $document, ?\DateTimeImmutable $dated): RecordErasure
            {
                ($this->record)($record, $id, $document, $dated);

                return $this->retention->retained($record, $id, $document, $dated);
            }
        };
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
