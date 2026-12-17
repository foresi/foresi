<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Tests\Import\Infrastructure;

use Foresi\Import\Infrastructure\ImportDirEnvVarProcessor;
use Foresi\Import\Infrastructure\Maintenance\ImportHealthCheck;
use Foresi\Import\Infrastructure\Maintenance\PurgeImports;
use Foresi\Instance\Application\Schedule\RunOperatorTask;
use Foresi\Instance\Infrastructure\Schedule\ForesiSchedule;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Scheduler\Generator\MessageContext;
use Symfony\Component\Scheduler\Trigger\PeriodicalTrigger;

/**
 * The worker keeps the imports in order on its schedule, so an installation needs
 * no cron for them, and the import files can live on a data volume.
 */
final class ImportMaintenanceScheduleTest extends KernelTestCase
{
    public function testTheScheduleSendsThePurgeDailyAndTheHealthCheckEveryFifteenMinutes(): void
    {
        self::bootKernel();
        $schedule = self::getContainer()->get(ForesiSchedule::class)->getSchedule();

        $sent = [];
        foreach ($schedule->getRecurringMessages() as $recurring) {
            $trigger = $recurring->getTrigger();
            self::assertInstanceOf(PeriodicalTrigger::class, $trigger);
            $context = new MessageContext('foresi', $recurring->getId(), $trigger, \DateTimeImmutable::createFromInterface(self::getContainer()->get('clock')->now()));
            foreach ($recurring->getProvider()->getMessages($context) as $message) {
                if ($message instanceof RunOperatorTask) {
                    $sent[] = [$message->task, (string) $trigger];
                }
            }
        }

        self::assertContains([PurgeImports::NAME, 'every 1 day'], $sent);
        self::assertContains([ImportHealthCheck::NAME, 'every 15 minutes'], $sent);
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function directories(): iterable
    {
        yield 'empty' => ['', '/srv/a/releases/1/var/imports'];
        yield 'blank' => ['  ', '/srv/a/releases/1/var/imports'];
        yield 'relative' => ['var/uploads', '/srv/a/releases/1/var/uploads'];
        yield 'relative with a slash' => ['var/uploads/', '/srv/a/releases/1/var/uploads'];
        yield 'absolute' => ['/var/lib/foresi/imports', '/var/lib/foresi/imports'];
        yield 'absolute with a slash' => [' /var/lib/foresi/imports/ ', '/var/lib/foresi/imports'];
    }

    #[DataProvider('directories')]
    public function testTheImportDirectoryResolves(string $value, string $directory): void
    {
        $processor = new ImportDirEnvVarProcessor('/srv/a/releases/1');

        self::assertSame($directory, $processor->getEnv('import_dir', 'APP_IMPORT_DIR', static fn (): string => $value));
        self::assertSame(['import_dir' => 'string'], ImportDirEnvVarProcessor::getProvidedTypes());
    }

    public function testAnImportDirectoryThatIsNoStringIsRefused(): void
    {
        $this->expectExceptionMessageIsOrContains('APP_IMPORT_DIR must be a string');

        new ImportDirEnvVarProcessor('/srv/a')->getEnv('import_dir', 'APP_IMPORT_DIR', static fn (): bool => true);
    }
}
