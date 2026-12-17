<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Tests\TaxesAndContributions\Integration\Privacy;

use Foresi\Country\CountryBundle;
use Foresi\Country\Integration\Privacy\CzechRepublic\CzechRetentionRules;
use Foresi\Privacy\Contract\PersonalValues;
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
use Foresi\Shared\Domain\Id;
use Foresi\TaxesAndContributions\Application\AddStatusInput;
use Foresi\TaxesAndContributions\Application\SetAuthorityAccountInput;
use Foresi\TaxesAndContributions\Application\SetYearInputsInput;
use Foresi\TaxesAndContributions\Application\TaxesAccess;
use Foresi\TaxesAndContributions\Integration\Privacy\TaxesAndContributionsPersonalData;
use Foresi\Tests\Support\Privacy\InMemoryPersonalDataExport;
use Foresi\Tests\TaxesAndContributions\Support\TaxesTestCase;

/**
 * The owner profile belongs to the owner of the firm: found for their user,
 * with its dated statuses, and for nobody else. The test firm is Czech: what
 * it keeps is kept 10 years from the end of the year of the record.
 */
final class TaxesAndContributionsPersonalDataTest extends TaxesTestCase
{
    /** @var list<array{string, string, RetainedDocument, ?\DateTimeImmutable}> what the source retained, by kind, id, document and date */
    private array $retainedAs = [];

    public function testFindsTheProfileAndItsStatusesForTheOwner(): void
    {
        $activity = $this->writes()->addStatus(new AddStatusInput('activity', 'main', '2026-01-01'));
        $sickness = $this->writes()->addStatus(new AddStatusInput('sickness_insurance', 'on', '2026-01-01', '10000.00'));
        $this->em->clear();

        $found = $this->source()->find(new DataSubject([], [Id::generate(), $this->owner->user()->id()]));

        $expected = [['owner_profile', '1', 'user'], ['owner_status_period', $activity->id, 'user'], ['owner_status_period', $sickness->id, 'user']];
        sort($expected);
        $actual = array_map(static fn (FoundRecord $record): array => [$record->record, $record->id, $record->by->value], $found->all());
        sort($actual);
        self::assertSame($expected, $actual);
    }

    public function testFindsNothingForAnotherPersonOrBeforeTheProfileExists(): void
    {
        self::assertTrue($this->source()->find(new DataSubject([], [$this->owner->user()->id()]))->isEmpty(), 'Nothing is entered yet.');

        $this->writes()->addStatus(new AddStatusInput('activity', 'main', '2026-01-01'));

        self::assertTrue($this->source()->find(new DataSubject([], [$this->member->user()->id()]))->isEmpty());
        self::assertTrue($this->source()->find(new DataSubject([Id::generate()], [], ['owner@example.com'], ['Example Person']))->isEmpty());
    }

    public function testExportsTheProfileWithItsStatuses(): void
    {
        $status = $this->writes()->addStatus(new AddStatusInput('activity', 'main', '2026-01-01'));
        $this->writes()->setAuthority(new SetAuthorityAccountInput('social', '000000-1234567890/0710', '1234'));
        $this->em->clear();
        $subject = new DataSubject([], [$this->owner->user()->id()]);
        $export = new InMemoryPersonalDataExport();

        $this->source()->export($subject, $this->source()->find($subject), $export);

        self::assertSame(['owner_profile', 'owner_status_period'], array_keys($export->records));
        $profile = $export->valuesOf('owner_profile', '1');
        self::assertIsArray($profile);
        self::assertSame([1, [], [['authority' => 'social', 'account' => '000000-1234567890/0710', 'variable_symbol' => '1234']]], [$profile['id'], $profile['years'], $profile['authorities']]);
        self::assertSame(['main', '1'], [$export->valuesOf('owner_status_period', $status->id)['value'] ?? null, $export->valuesOf('owner_status_period', $status->id)['profile_id'] ?? null]);
        self::assertSame([], $export->files);
    }

    public function testExportsOnlyWhatWasFound(): void
    {
        $status = $this->writes()->addStatus(new AddStatusInput('activity', 'main', '2026-01-01'));
        $this->writes()->addStatus(new AddStatusInput('health_minimum_exempt', 'yes', '2026-01-01'));
        $export = new InMemoryPersonalDataExport();

        $this->source()->export(new DataSubject([], [$this->owner->user()->id()]), new FoundRecords(new FoundRecord('owner_status_period', $status->id, FoundBy::User)), $export);

        self::assertSame(['owner_status_period' => [$status->id]], array_map(array_keys(...), $export->records));
        $this->source()->export(new DataSubject([], [$this->owner->user()->id()]), new FoundRecords(new FoundRecord('owner_profile', '1', FoundBy::User)), $export);
        self::assertSame(['owner_status_period', 'owner_profile'], array_keys($export->records));
    }

    public function testErasureKeepsTheProfileAndItsStatusesUnchangedToTheEndOfWhatTheyCover(): void
    {
        if (!class_exists(CountryBundle::class)) {
            self::markTestSkipped('The periods are those of the rules of the Country module.');
        }
        $first = $this->writes()->addStatus(new AddStatusInput('activity', 'main', '2023-05-01'));
        $second = $this->writes()->addStatus(new AddStatusInput('activity', 'secondary', '2025-01-01'));
        $third = $this->writes()->addStatus(new AddStatusInput('activity', 'main', '2026-02-01'));
        $sickness = $this->writes()->addStatus(new AddStatusInput('sickness_insurance', 'on', '2024-06-01', '10000.00'));
        $this->writes()->setYear(new SetYearInputsInput('2024'));
        $this->writes()->setYear(new SetYearInputsInput('2025'));
        $this->writes()->setAuthority(new SetAuthorityAccountInput('social', '000000-1234567890/0710', '1234'));
        $this->em->clear();
        $subject = new DataSubject([], [$this->owner->user()->id()]);
        $found = $this->source()->find($subject);
        $before = $this->rows();
        $context = new ErasureContext(Id::generate(), $this->clock->now());

        $outcome = $this->erase($subject, $found, $context);

        $retained = array_map(static fn (RecordErasure $record): array => [$record->record, $record->id, $record->legalBasis, $record->retainedUntil?->format('Y-m-d')], $outcome->retained());
        $basis = CzechRetentionRules::LEGAL_BASIS;
        $expected = [
            ['owner_profile', '1', $basis, '2035-12-31'],
            ['owner_status_period', $first->id, $basis, '2034-12-31'],
            ['owner_status_period', $second->id, $basis, '2036-12-31'],
            ['owner_status_period', $third->id, $basis, '2036-12-31'],
            ['owner_status_period', $sickness->id, $basis, '2036-12-31'],
        ];
        sort($expected);
        sort($retained);
        self::assertSame($expected, $retained);
        self::assertCount(5, $outcome->records);
        $dated = array_map(static fn (array $call): array => [$call[0], $call[1], $call[2], $call[3]?->format('Y-m-d H:i')], $this->retainedAs);
        $expectedDates = [
            ['owner_profile', '1', RetainedDocument::TaxRecord, '2025-12-31 00:00'],
            ['owner_status_period', $first->id, RetainedDocument::TaxRecord, '2024-12-31 00:00'],
            ['owner_status_period', $second->id, RetainedDocument::TaxRecord, '2026-01-31 00:00'],
            ['owner_status_period', $third->id, RetainedDocument::TaxRecord, '2026-11-20 10:00'],
            ['owner_status_period', $sickness->id, RetainedDocument::TaxRecord, '2026-11-20 10:00'],
        ];
        usort($dated, static fn (array $a, array $b): int => [$a[0], $a[1]] <=> [$b[0], $b[1]]);
        usort($expectedDates, static fn (array $a, array $b): int => [$a[0], $a[1]] <=> [$b[0], $b[1]]);
        self::assertSame($expectedDates, $dated, 'The profile by its last year, a status by the day before the next of its kind, or today while it is in force.');
        self::assertSame($before, $this->rows());
        self::assertSame([], $context->workAfterwards());
    }

    public function testAProfileWithoutAYearIsKeptFromToday(): void
    {
        if (!class_exists(CountryBundle::class)) {
            self::markTestSkipped('The periods are those of the rules of the Country module.');
        }
        $this->writes()->setAuthority(new SetAuthorityAccountInput('social', '000000-1234567890/0710', '1234'));
        $this->em->clear();
        $subject = new DataSubject([], [$this->owner->user()->id()]);

        $outcome = $this->erase($subject, $this->source()->find($subject), new ErasureContext(Id::generate(), $this->clock->now()));

        self::assertEquals([RecordErasure::retained('owner_profile', '1', CzechRetentionRules::LEGAL_BASIS, new \DateTimeImmutable('2036-12-31'))], $outcome->records);
        self::assertEquals([['owner_profile', '1', RetainedDocument::TaxRecord, $this->clock->now()]], $this->retainedAs);
    }

    public function testWhenTheirPeriodEndsTheInputsOfTheYearsAreErasedAndTheStatusesDeleted(): void
    {
        $status = $this->writes()->addStatus(new AddStatusInput('activity', 'main', '2024-01-01'));
        $kept = $this->writes()->addStatus(new AddStatusInput('health_minimum_exempt', 'yes', '2024-01-01'));
        $this->writes()->setYear(new SetYearInputsInput('2024', children: [['label' => 'Example Child', 'birth_date' => '2020-05-01']]));
        $this->writes()->setAuthority(new SetAuthorityAccountInput('social', '000000-1234567890/0710', '1234'));
        $this->em->clear();
        $gone = Id::generate();
        $found = new FoundRecords(
            new FoundRecord('owner_profile', '1', FoundBy::Contact),
            new FoundRecord('owner_status_period', $status->id, FoundBy::Contact),
            new FoundRecord('owner_status_period', $gone, FoundBy::Contact),
        );
        $context = new ErasureContext(Id::generate(), new \DateTimeImmutable('2035-01-01 03:00:00'), retentionEnded: true);

        $outcome = $this->erase(new DataSubject([], [$this->owner->user()->id()]), $found, $context);

        self::assertEquals([
            RecordErasure::erased('owner_profile', '1'),
            RecordErasure::deleted('owner_status_period', $status->id),
            RecordErasure::deleted('owner_status_period', $gone),
        ], $outcome->records);
        self::assertSame([], $this->retainedAs);
        [$profiles, $statuses] = $this->rows();
        self::assertCount(1, $profiles);
        [$years, $authorities] = [$profiles[0]['years'], $profiles[0]['authorities']];
        self::assertIsString($years);
        self::assertIsString($authorities);
        self::assertSame([[], [['authority' => 'social', 'account' => '000000-1234567890/0710', 'variable_symbol' => '1234']]], [json_decode($years, true), json_decode($authorities, true)], 'The inputs of the years go, the accounts of the authorities stay.');
        self::assertSame([$kept->id], array_column($statuses, 'id'), 'A status not given stays.');
        self::assertSame([], $context->workAfterwards());
    }

    public function testRefusesARecordItNeverKeeps(): void
    {
        $this->expectException(\LogicException::class);
        $this->expectExceptionMessageIsOrContains('Taxes and contributions keep no record "owner_year".');

        $this->source()->erase(new DataSubject([], [$this->owner->user()->id()]), new FoundRecords(new FoundRecord('owner_year', '2024', FoundBy::Contact)), new ErasureContext(Id::generate(), $this->clock->now()));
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
     * @return array{list<array<string, mixed>>, list<array<string, mixed>>} the profile and the statuses
     */
    private function rows(): array
    {
        $connection = $this->em->getConnection();

        return [$connection->fetchAllAssociative('SELECT * FROM taxes_owner_profile'), $connection->fetchAllAssociative('SELECT * FROM taxes_status_period ORDER BY id')];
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

    private function source(): TaxesAndContributionsPersonalData
    {
        $container = self::getContainer();

        return new TaxesAndContributionsPersonalData($this->em, $container->get(RecordValues::class), $container->get(TaxesAccess::class), $container->get(PersonalValues::class), $this->recordingRetention());
    }
}
