<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Tests\Instance\Integration;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use Foresi\Instance\Infrastructure\Upgrade\PreMigrateDump;
use Foresi\Instance\Infrastructure\Upgrade\UpgradeLock;
use Foresi\Tests\Instance\Support\TellingUpgradeStep;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Lock\Key;
use Symfony\Component\Lock\Store\DoctrineDbalPostgreSqlStore;

/**
 * app:upgrade on the database of the tests, PostgreSQL or SQLite: a database one migration
 * behind this release is dumped and migrated; one a newer release migrated is refused; a
 * second upgrade does not run while the first holds the lock.
 */
final class UpgradeCommandTest extends KernelTestCase
{
    private Connection $db;
    private string $backups;

    protected function setUp(): void
    {
        // Without debug: the backtrace of every query of the migrations would not fit in memory.
        self::bootKernel(['debug' => false]);
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $this->db = $entityManager->getConnection();
        new SchemaTool($entityManager)->dropDatabase();
        $backups = self::getContainer()->getParameter('app.backup_dir');
        self::assertIsString($backups);
        $this->backups = $backups;
        $this->removeDumps();
        TellingUpgradeStep::reset();
    }

    protected function tearDown(): void
    {
        TellingUpgradeStep::reset();
        $this->removeDumps();
        new SchemaTool(self::getContainer()->get(EntityManagerInterface::class))->dropDatabase();
        parent::tearDown();
    }

    public function testADatabaseOneReleaseBehindIsDumpedMigratedAndGetsItsViewsOnce(): void
    {
        [$previous, $last] = $this->oneMigrationBehind();
        // Dumps of earlier upgrades, oldest first, and a file of the operator's.
        if (!is_dir($this->backups)) {
            mkdir($this->backups, 0o700, true);
        }
        foreach (['20260101000000-20260102000000', '20260102000000-20260103000000', '20260103000000-20260104000000'] as $age => $name) {
            file_put_contents($this->backups.'/'.PreMigrateDump::PREFIX.$name.'.dump', 'old');
            touch($this->backups.'/'.PreMigrateDump::PREFIX.$name.'.dump', time() - 3600 * (3 - $age));
        }
        file_put_contents($this->backups.'/notes.txt', 'mine');

        $upgrade = $this->console('app:upgrade');

        self::assertSame(Command::SUCCESS, $upgrade->getStatusCode(), $upgrade->getDisplay());
        self::assertContains($last, $this->executed());
        self::assertGreaterThan(0, $this->db->fetchOne('SELECT COUNT(*) FROM saved_view'));
        $dump = \sprintf('%s/%s%s-%s.%s', $this->backups, PreMigrateDump::PREFIX, $this->timestamp($previous), $this->timestamp($last), $this->db->getDatabasePlatform() instanceof PostgreSQLPlatform ? 'dump' : 'sqlite');
        self::assertFileExists($dump);
        self::assertStringStartsWith($this->db->getDatabasePlatform() instanceof PostgreSQLPlatform ? 'PGDMP' : 'SQLite format 3', (string) file_get_contents($dump, length: 16));
        self::assertSame(0o600, fileperms($dump) & 0o777);
        // The newest three are kept, and nothing that is not a dump is touched.
        self::assertSame([
            PreMigrateDump::PREFIX.'20260102000000-20260103000000.dump',
            PreMigrateDump::PREFIX.'20260103000000-20260104000000.dump',
            basename($dump),
        ], array_map(basename(...), $this->dumps()));
        self::assertFileExists($this->backups.'/notes.txt');
        unlink($this->backups.'/notes.txt');

        $executed = $this->executed();
        $again = $this->console('app:upgrade');

        self::assertSame(Command::SUCCESS, $again->getStatusCode(), $again->getDisplay());
        self::assertStringContainsString('No pending migrations.', $again->getDisplay());
        self::assertSame($executed, $this->executed());
        self::assertCount(PreMigrateDump::KEEP, $this->dumps());
    }

    public function testANewDatabaseIsMigratedWithoutADump(): void
    {
        $upgrade = $this->console('app:upgrade');

        self::assertSame(Command::SUCCESS, $upgrade->getStatusCode(), $upgrade->getDisplay());
        self::assertStringContainsString('A new database: nothing to dump.', $upgrade->getDisplay());
        self::assertSame([], $this->dumps());
    }

    public function testTheStepsOfTheModulesRunOnceMigratedAndSayWhatTheyDid(): void
    {
        TellingUpgradeStep::$says = 'Applied again 2 erasures.';

        $upgrade = $this->console('app:upgrade');

        self::assertSame(Command::SUCCESS, $upgrade->getStatusCode(), $upgrade->getDisplay());
        self::assertSame(1, TellingUpgradeStep::$runs);
        self::assertStringContainsString('Applied again 2 erasures.', $upgrade->getDisplay());
        TellingUpgradeStep::$says = null;
        $again = $this->console('app:upgrade');
        self::assertSame(2, TellingUpgradeStep::$runs, 'A step runs on every upgrade, and does nothing when there is nothing to do.');
        self::assertStringNotContainsString('Applied again', $again->getDisplay());
    }

    public function testAFailedStepFailsTheUpgradeAndKeepsTheMigrations(): void
    {
        TellingUpgradeStep::$failing = true;

        $upgrade = $this->console('app:upgrade');

        self::assertSame(Command::FAILURE, $upgrade->getStatusCode());
        $display = preg_replace('/\s+/', ' ', $upgrade->getDisplay());
        self::assertStringContainsString('The upgrade step tests-telling failed; the migrations stay. Fix it and run this command again.', (string) $display);
        self::assertStringContainsString('The ledger is not readable.', (string) $display);
        self::assertNotSame([], $this->executed());
        self::assertStringNotContainsString('up to date', (string) $display);
    }

    public function testADatabaseANewerReleaseMigratedIsRefused(): void
    {
        $this->oneMigrationBehind();
        $newer = 'Foresi\\Instance\\Migrations\\Version29991231000000';
        $this->db->insert('doctrine_migration_versions', ['version' => $newer]);
        $executed = $this->executed();

        $upgrade = $this->console('app:upgrade');

        self::assertSame(Command::FAILURE, $upgrade->getStatusCode());
        $display = preg_replace('/\s+/', ' ', $upgrade->getDisplay()) ?? '';
        self::assertStringContainsString('a newer Foresi migrated this database', $display);
        self::assertStringContainsString($newer, $display);
        self::assertSame($executed, $this->executed());
        self::assertSame([], $this->dumps());
    }

    public function testWithoutBackupAndWithAModuleRemovedTheUpgradeRunsWithoutADump(): void
    {
        [, $last] = $this->oneMigrationBehind();
        $removed = 'Foresi\\Removed\\Migrations\\Version20260101000000';
        $this->db->insert('doctrine_migration_versions', ['version' => $removed]);

        $upgrade = $this->console('app:upgrade', ['--no-backup' => true]);

        self::assertSame(Command::SUCCESS, $upgrade->getStatusCode(), $upgrade->getDisplay());
        self::assertStringContainsString('belong to modules no longer installed', preg_replace('/\s+/', ' ', $upgrade->getDisplay()) ?? '');
        self::assertContains($last, $this->executed());
        self::assertContains($removed, $this->executed());
        self::assertSame([], $this->dumps());
    }

    public function testASecondUpgradeWaitsForTheFirstAndThenGivesUp(): void
    {
        [, $last] = $this->oneMigrationBehind();
        // The first upgrade, from another connection (PostgreSQL) or process (SQLite's file lock).
        $url = $_SERVER['DATABASE_URL'] ?? null;
        $store = $this->db->getDatabasePlatform() instanceof PostgreSQLPlatform && \is_string($url)
            ? new DoctrineDbalPostgreSqlStore($url)
            : self::getContainer()->get(UpgradeLock::class)->store();
        $held = new Key(UpgradeLock::RESOURCE);
        $store->save($held);
        try {
            $waiting = $this->console('app:upgrade', ['--lock-timeout' => '0']);

            self::assertSame(Command::FAILURE, $waiting->getStatusCode());
            self::assertStringContainsString('Another upgrade of this database is still running', preg_replace('/\s+/', ' ', $waiting->getDisplay()) ?? '');
            self::assertNotContains($last, $this->executed());
            self::assertSame([], $this->dumps());
        } finally {
            $store->delete($held);
        }

        self::assertSame(Command::SUCCESS, $this->console('app:upgrade', ['--lock-timeout' => '0'])->getStatusCode());
        self::assertContains($last, $this->executed());
    }

    /**
     * Migrates the database to the migration before the last one.
     *
     * @return array{string, string} the version it stands at and the one still pending
     */
    private function oneMigrationBehind(): array
    {
        $migrations = self::getContainer()->get('doctrine.migrations.dependency_factory');
        $versions = array_map(static fn (\Doctrine\Migrations\Metadata\AvailableMigration $migration): string => (string) $migration->getVersion(), $migrations->getMigrationPlanCalculator()->getMigrations()->getItems());
        [$previous, $last] = \array_slice($versions, -2);
        $migrate = $this->console('doctrine:migrations:migrate', ['version' => $previous]);
        self::assertSame(Command::SUCCESS, $migrate->getStatusCode(), $migrate->getDisplay());
        self::assertNotContains($last, $this->executed());

        return [$previous, $last];
    }

    /**
     * @return list<string>
     */
    private function executed(): array
    {
        $versions = array_values(array_filter($this->db->fetchFirstColumn('SELECT version FROM doctrine_migration_versions'), \is_string(...)));
        sort($versions);

        return $versions;
    }

    /**
     * @return list<string>
     */
    private function dumps(): array
    {
        $dumps = glob($this->backups.'/'.PreMigrateDump::PREFIX.'*');

        return false === $dumps ? [] : $dumps;
    }

    private function removeDumps(): void
    {
        foreach ($this->dumps() as $file) {
            unlink($file);
        }
    }

    private function timestamp(string $version): string
    {
        return substr($version, -14);
    }

    /**
     * @param array<string, mixed> $input
     */
    private function console(string $command, array $input = []): CommandTester
    {
        $application = new Application(self::$kernel ?? throw new \LogicException('No kernel.'));
        $tester = new CommandTester($application->find($command));
        $tester->execute($input, ['interactive' => false]);

        return $tester;
    }
}
