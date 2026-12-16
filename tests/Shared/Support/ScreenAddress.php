<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Tests\Shared\Support;

use Foresi\Ui\UiBundle;

/**
 * The address of a screen a test expects: the path where Ui is installed, null on an
 * installation without it, which has no screens (ADR 0061), as the Headless set of the
 * module subsets runs the tests.
 */
final class ScreenAddress
{
    public static function of(string $path): ?string
    {
        return class_exists(UiBundle::class) ? $path : null;
    }
}
