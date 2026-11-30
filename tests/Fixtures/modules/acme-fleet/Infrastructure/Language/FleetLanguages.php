<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Acme\Fleet\Infrastructure\Language;

use Foresi\Shared\Contract\Language\Language;
use Foresi\Shared\Contract\Language\LanguageSource;

/**
 * A language pack (module API 3.8): the module offers German; its translations are
 * translations/messages.de.yaml, and a text without one is shown in English.
 */
final readonly class FleetLanguages implements LanguageSource
{
    public function languages(): array
    {
        return [new Language('de', 'Deutsch')];
    }
}
