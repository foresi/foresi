<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Shared\Contract\Language;

use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;

/**
 * The languages a module contributes (ADR 0052), such as a language pack; the
 * translations are the module's own catalogues. A text without a translation is
 * shown in English. The list is fixed when the container is built, so a source
 * is created there without a container: its constructor takes no required
 * argument and its answer is constant. A code has one source.
 */
#[AutoconfigureTag(self::TAG)]
interface LanguageSource
{
    public const string TAG = 'foresi.shared.language';

    /**
     * @return list<Language>
     */
    public function languages(): array;
}
