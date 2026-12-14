<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Tests\Instance\Integration;

use Foresi\Instance\Infrastructure\Upgrade\RequiredSettings;
use Foresi\Kernel;
use PHPUnit\Framework\TestCase;

/**
 * Every environment variable the application reads has a default in the container, or an
 * installation must set it and the documentation says so. A variable with its default only
 * in .env breaks a server whose environment predates it: every request that reads it fails.
 */
final class EnvironmentDefaultsTest extends TestCase
{
    /**
     * Env var processors that give an absent variable a value themselves.
     */
    private const array DEFAULTING_PROCESSORS = [
        // Symfony's: null when the variable is absent.
        'default',
        // MAIL_INBOUND_*, then the old BANK_INBOX_*, then a default (LegacyMailSettings).
        'mail_inbound',
    ];

    public function testEveryVariableHasADefaultOrIsRequired(): void
    {
        $container = $this->dumpedContainer();
        preg_match_all('{%env\(((?:\w*+:)*+\w++)\)%}', $container, $reads);
        preg_match_all('{key="env\((\w++)\)"}', $container, $defaults);
        $required = [...RequiredSettings::ALWAYS, ...RequiredSettings::OF_MODULES];

        $lacking = [];
        foreach (array_unique($reads[1]) as $read) {
            $parts = explode(':', $read);
            $name = array_pop($parts);
            if ([] !== array_intersect($parts, self::DEFAULTING_PROCESSORS) || \in_array($name, $defaults[1], true) || \in_array($name, $required, true)) {
                continue;
            }
            $lacking[] = $name;
        }

        self::assertSame([], array_values(array_unique($lacking)), 'Give these a default in the container, such as $container->parameters()->set(\'env(NAME)\', \'\'), or add them to RequiredSettings and mark them "# Required:" in .env.');
    }

    public function testTheRequiredVariablesAreDocumentedAsRequired(): void
    {
        preg_match_all('/^# Required:\s*(.+?)\.?$/m', (string) file_get_contents(\dirname(__DIR__, 3).'/.env'), $marked);
        $documented = array_merge(...array_map(static fn (string $names): array => array_map(trim(...), explode(',', $names)), $marked[1]));
        sort($documented);
        $required = [...RequiredSettings::ALWAYS, ...RequiredSettings::OF_MODULES];
        sort($required);

        self::assertSame($required, $documented);
    }

    public function testAMissingRequiredVariableIsNamed(): void
    {
        self::assertSame(['DEFAULT_URI', 'MAIL_SECRET_KEYS'], RequiredSettings::missing(['APP_SECRET' => 'x', 'DATABASE_URL' => 'sqlite:///:memory:']));
        self::assertSame([], RequiredSettings::missing(['APP_SECRET' => 'x', 'DATABASE_URL' => 'x', 'DEFAULT_URI' => 'x', 'MAIL_SECRET_KEYS' => '']));
    }

    /**
     * The production container as compiled, with every parameter and every argument: the test
     * environment turns some features off, and with them the variables they read. It is built
     * in debug mode into the test cache, where a later run finds it.
     */
    private function dumpedContainer(): string
    {
        $cacheDir = $_SERVER['APP_CACHE_DIR'] ?? null;
        $_SERVER['APP_CACHE_DIR'] = \dirname(__DIR__, 3).'/var/cache/test/environment-defaults';
        try {
            $kernel = new Kernel('prod', true);
            $kernel->boot();
            $file = $kernel->getContainer()->getParameter('debug.container.dump');
            $kernel->shutdown();
        } finally {
            if (null === $cacheDir) {
                unset($_SERVER['APP_CACHE_DIR']);
            } else {
                $_SERVER['APP_CACHE_DIR'] = $cacheDir;
            }
        }
        self::assertFileExists($file);

        return (string) file_get_contents($file);
    }
}
