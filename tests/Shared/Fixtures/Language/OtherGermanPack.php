<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Tests\Shared\Fixtures\Language;

use Foresi\Shared\Contract\Language\Language;
use Foresi\Shared\Contract\Language\LanguageSource;

/**
 * Another pack that claims German.
 */
final readonly class OtherGermanPack implements LanguageSource
{
    public function languages(): array
    {
        return [new Language('de', 'Deutsch'), new Language('fr', 'Français')];
    }
}
