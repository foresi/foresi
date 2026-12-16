<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Tests\Shared\Support;

use Foresi\Ui\UiBundle;
use PHPUnit\Framework\Assert;

/**
 * The address of a screen a test expects: the path where Ui is installed, null on an
 * installation without it, which has no screens (ADR 0061), as the Headless set and the
 * module subsets run the tests.
 */
final class ScreenAddress
{
    public static function of(string $path): ?string
    {
        return class_exists(UiBundle::class) ? $path : null;
    }

    public static function installed(): bool
    {
        return class_exists(UiBundle::class);
    }

    /**
     * Skips a test of what the screens add, such as the links of a mail to its pages.
     */
    public static function screensNeeded(string $what): void
    {
        if (!self::installed()) {
            Assert::markTestSkipped($what.' come from the screens, which are not installed.');
        }
    }

    /**
     * Skips a test of what a list gets from the data sources of the screens: its attribute
     * fields, the views that filter on them and their sorts. Without Ui a list has only the
     * fields its module declares, until the data sources move out of Ui (ADR 0061).
     */
    public static function listFieldsNeeded(): void
    {
        if (!self::installed()) {
            Assert::markTestSkipped('The fields of the list come from the data sources of the screens, which are not installed.');
        }
    }
}
