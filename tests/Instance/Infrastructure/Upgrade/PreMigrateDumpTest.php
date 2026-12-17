<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Tests\Instance\Infrastructure\Upgrade;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Platforms\MySQLPlatform;
use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Foresi\Instance\Infrastructure\Upgrade\PreMigrateDump;
use PHPUnit\Framework\TestCase;

/**
 * A dump that fails leaves nothing behind, and a database Foresi cannot dump is refused.
 * UpgradeCommandTest covers the dumps that succeed, on PostgreSQL and SQLite.
 */
final class PreMigrateDumpTest extends TestCase
{
    private string $directory;

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir().'/foresi-dump-'.bin2hex(random_bytes(4));
    }

    protected function tearDown(): void
    {
        $files = glob($this->directory.'/*');
        foreach (false === $files ? [] : $files as $file) {
            unlink($file);
        }
        if (is_dir($this->directory)) {
            rmdir($this->directory);
        }
    }

    public function testAFailedPgDumpLeavesNoFile(): void
    {
        $dump = new PreMigrateDump($this->connection(new PostgreSQLPlatform()), $this->directory, 'false --ignored');

        try {
            $dump->dump('Foresi\\Work\\Migrations\\Version20261101000000', 'Foresi\\Work\\Migrations\\Version20261201000000');
            self::fail('The dump did not fail.');
        } catch (\RuntimeException $failure) {
            self::assertStringContainsString('false --ignored --format=custom --no-owner --no-privileges failed with exit code 1', $failure->getMessage());
        }
        self::assertSame([], glob($this->directory.'/*'));
    }

    public function testAnEmptyDumpIsAFailure(): void
    {
        $dump = new PreMigrateDump($this->connection(new PostgreSQLPlatform()), $this->directory, 'true');

        $this->expectExceptionMessageIsOrContains('The dump is empty.');

        $dump->dump('Version1', 'Version2');
    }

    public function testADatabaseOfAnotherKindIsRefused(): void
    {
        $dump = new PreMigrateDump($this->connection(new MySQLPlatform()), $this->directory, 'pg_dump');

        $this->expectExceptionMessageIsOrContains('back it up yourself and run the upgrade with --no-backup');

        $dump->dump('Version1', 'Version2');
    }

    private function connection(object $platform): Connection
    {
        $connection = self::createStub(Connection::class);
        $connection->method('getDatabasePlatform')->willReturn($platform);
        $connection->method('getParams')->willReturn(['host' => '127.0.0.1', 'port' => 5432, 'user' => 'foresi', 'password' => 'secret', 'dbname' => 'foresi']);

        return $connection;
    }
}
