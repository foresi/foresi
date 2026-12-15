<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Tests\Shared\Infrastructure\Version;

use Foresi\Shared\Infrastructure\Version\InstalledVersion;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Finder\Finder;

/**
 * app.version is the installation's own version, never a constant somebody has to update: /health
 * once reported 0.4.0 for ten releases.
 */
final class AppVersionParameterTest extends KernelTestCase
{
    public function testTheParameterIsTheInstalledVersion(): void
    {
        $container = self::getContainer();
        $projectDir = $container->getParameter('kernel.project_dir');

        self::assertSame(InstalledVersion::of($projectDir), $container->getParameter('app.version'));
    }

    public function testNoConfigurationSetsTheVersion(): void
    {
        $projectDir = self::getContainer()->getParameter('kernel.project_dir');
        $files = new Finder()->files()->in([$projectDir.'/config', $projectDir.'/src/*/config'])->name(['*.yaml', '*.yml', '*.php', '*.xml']);

        $setting = [];
        foreach ($files as $file) {
            if (1 === preg_match('/^\s*app\.version\s*:|[\'"]app\.version[\'"]\s*(?:,|=>)/m', $file->getContents())) {
                $setting[] = $file->getRelativePathname();
            }
        }

        self::assertSame([], $setting, 'app.version comes from InstalledVersion, not from a constant');
        self::assertFileDoesNotExist($projectDir.'/'.InstalledVersion::FILE, 'VERSION is written by a build, never committed');
    }
}
