<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Tests\Instance\Support;

use Foresi\Instance\Contract\UpgradeStep;

/**
 * An upgrade step that says what a test tells it to, or fails. The setting is
 * static, as the step is a service of the container and the test sets it.
 */
final class TellingUpgradeStep implements UpgradeStep
{
    public const string NAME = 'tests-telling';

    public static ?string $says = null;

    public static bool $failing = false;

    public static int $runs = 0;

    public static function reset(): void
    {
        self::$says = null;
        self::$failing = false;
        self::$runs = 0;
    }

    public function name(): string
    {
        return self::NAME;
    }

    public function run(): ?string
    {
        ++self::$runs;
        if (self::$failing) {
            throw new \RuntimeException('The ledger is not readable.');
        }

        return self::$says;
    }
}
