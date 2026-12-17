<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Tests\Instance\Infrastructure\Upgrade;

use Foresi\Instance\Infrastructure\Upgrade\BackupDirEnvVarProcessor;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\Exception\RuntimeException;

/**
 * APP_BACKUP_DIR: empty is var/backups of the release, a relative path is read from the
 * release, an absolute one stays as it is.
 */
final class BackupDirEnvVarProcessorTest extends TestCase
{
    /**
     * @return iterable<string, array{string, string}>
     */
    public static function values(): iterable
    {
        yield 'empty' => ['', '/srv/release/var/backups'];
        yield 'blank' => ['  ', '/srv/release/var/backups'];
        yield 'relative' => ['var/dumps/', '/srv/release/var/dumps'];
        yield 'absolute' => [' /var/lib/foresi/backups/ ', '/var/lib/foresi/backups'];
    }

    #[DataProvider('values')]
    public function testTheDirectory(string $value, string $directory): void
    {
        self::assertSame($directory, new BackupDirEnvVarProcessor('/srv/release')->getEnv('backup_dir', 'APP_BACKUP_DIR', static fn (): string => $value));
    }

    public function testANonStringIsRefused(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessageIsOrContains('APP_BACKUP_DIR must be a string');

        new BackupDirEnvVarProcessor('/srv/release')->getEnv('backup_dir', 'APP_BACKUP_DIR', static fn (): int => 1);
    }

    public function testItProvidesItsPrefix(): void
    {
        self::assertSame(['backup_dir' => 'string'], BackupDirEnvVarProcessor::getProvidedTypes());
    }
}
