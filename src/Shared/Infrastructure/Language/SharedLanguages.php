<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Shared\Infrastructure\Language;

use Foresi\Shared\Contract\Language\Language;
use Foresi\Shared\Contract\Language\LanguageSource;

/**
 * The languages every module of Foresi is translated to; English is the base.
 */
final readonly class SharedLanguages implements LanguageSource
{
    public function languages(): array
    {
        return [new Language('en', 'English'), new Language('cs', 'Čeština')];
    }
}
