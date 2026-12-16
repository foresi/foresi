<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Tests\TaxesAndContributions\Integration\Privacy;

use Foresi\Privacy\Contract\RecordValues;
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
use Foresi\TaxesAndContributions\Application\TaxesAccess;
use Foresi\TaxesAndContributions\Integration\Privacy\TaxesAndContributionsPersonalData;
use Foresi\Tests\Support\Privacy\InMemoryPersonalDataExport;
use Foresi\Tests\TaxesAndContributions\Support\TaxesTestCase;

/**
 * The owner profile belongs to the owner of the firm: found for their user,
 * with its dated statuses, and for nobody else.
 */
final class TaxesAndContributionsPersonalDataTest extends TaxesTestCase
{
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

    public function testErasureKeepsTheProfileAndItsStatusesUnchanged(): void
    {
        $activity = $this->writes()->addStatus(new AddStatusInput('activity', 'main', '2026-01-01'));
        $this->writes()->setAuthority(new SetAuthorityAccountInput('social', '000000-1234567890/0710', '1234'));
        $this->em->clear();
        $subject = new DataSubject([], [$this->owner->user()->id()]);
        $found = $this->source()->find($subject);
        $connection = $this->em->getConnection();
        $before = [$connection->fetchAllAssociative('SELECT * FROM taxes_owner_profile'), $connection->fetchAllAssociative('SELECT * FROM taxes_status_period ORDER BY id')];
        $context = new ErasureContext(Id::generate(), $this->clock->now());

        $outcome = $this->em->wrapInTransaction(function () use ($subject, $found, $context): ErasureOutcome {
            $outcome = $this->source()->erase($subject, $found, $context);
            $this->em->flush();

            return $outcome;
        });

        $retained = array_map(static fn (RecordErasure $record): array => [$record->record, $record->id, $record->legalBasis, $record->retainedUntil], $outcome->retained());
        sort($retained);
        $basis = 'Accounting and tax records (VAT Act § 35(2), Accounting Act § 31(2))';
        self::assertSame([['owner_profile', '1', $basis, null], ['owner_status_period', $activity->id, $basis, null]], $retained);
        self::assertCount(2, $outcome->records);
        self::assertSame($before, [$connection->fetchAllAssociative('SELECT * FROM taxes_owner_profile'), $connection->fetchAllAssociative('SELECT * FROM taxes_status_period ORDER BY id')]);
        self::assertSame([], $context->workAfterwards());
    }

    private function source(): TaxesAndContributionsPersonalData
    {
        $container = self::getContainer();

        return new TaxesAndContributionsPersonalData($this->em, $container->get(RecordValues::class), $container->get(TaxesAccess::class));
    }
}
