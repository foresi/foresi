<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Tests\Privacy\Application;

use Foresi\Privacy\Application\Api\StartExportInput;
use Foresi\Privacy\Application\Export\ExportGeneration;
use Foresi\Privacy\Application\Export\GenerateExport;
use Foresi\Privacy\Application\Export\PurgeExpiredExports;
use Foresi\Privacy\Application\Export\PurgeExportsDaily;
use Foresi\Privacy\Domain\ExportState;
use Foresi\Privacy\Domain\PrivacyRequest;
use Foresi\Tests\Privacy\Support\PrivacyTestCase;

/**
 * An export is kept seven days, then removed once a day from 03:00.
 */
final class PurgeExpiredExportsTest extends PrivacyTestCase
{
    public function testAnExportIsRemovedSevenDaysAfterItWasReady(): void
    {
        $old = $this->exported();
        $this->clock->modify('+2 days');
        $fresh = $this->exported();
        $oldPath = $this->store()->path((string) $old->exportFileKey());
        self::assertNotNull($oldPath);

        $this->clock->modify('+5 days -1 second');
        self::assertSame(0, $this->purge()->run($this->now()), 'Not before its seven days are over.');
        $this->clock->modify('+1 second');
        self::assertSame(1, $this->purge()->run($this->now()));
        $this->em->clear();

        $old = $this->em->find(PrivacyRequest::class, $old->id());
        self::assertSame(ExportState::None, $old?->exportState());
        self::assertNull($old->exportFileKey());
        self::assertFileDoesNotExist($oldPath);
        self::assertDirectoryDoesNotExist(\dirname($oldPath), 'Its empty folder goes too.');
        self::assertSame(ExportState::Ready, $this->em->find(PrivacyRequest::class, $fresh->id())?->exportState());
        self::assertNotNull($this->store()->path((string) $fresh->exportFileKey()));
        self::assertSame(0, $this->purge()->run($this->now()), 'Nothing more is due.');
    }

    public function testTheDailyJobPurgesFromThreeInTheMorning(): void
    {
        $job = new PurgeExportsDaily($this->purge(), $this->clock);
        $request = $this->exported();
        $this->clock->modify('+8 days');

        self::assertSame('privacy-exports-purge', $job->name());
        $zone = new \DateTimeZone('UTC');
        self::assertSame($job->period(new \DateTimeImmutable('2026-12-14 03:00:00'), $zone), $job->period(new \DateTimeImmutable('2026-12-15 02:59:00'), $zone));
        self::assertNotSame($job->period(new \DateTimeImmutable('2026-12-14 02:59:00'), $zone), $job->period(new \DateTimeImmutable('2026-12-14 03:00:00'), $zone));
        $job->run(null);
        $this->em->clear();

        self::assertSame(ExportState::None, $this->em->find(PrivacyRequest::class, $request->id())?->exportState());
    }

    private function exported(): PrivacyRequest
    {
        $id = $this->request()->id();
        $this->writes()->startExport(new StartExportInput($id));
        self::getContainer()->get(ExportGeneration::class)->generate(new GenerateExport($id, 'en'));
        $this->em->clear();

        return $this->em->find(PrivacyRequest::class, $id) ?? throw new \LogicException('No request.');
    }

    private function purge(): PurgeExpiredExports
    {
        return self::getContainer()->get(PurgeExpiredExports::class);
    }

    private function now(): \DateTimeImmutable
    {
        return \DateTimeImmutable::createFromInterface($this->clock->now());
    }
}
