<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Country\Integration\Invoicing\Europe;

use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;

/**
 * The words of a language for a unit of measure, as a code of UN/ECE Recommendation 20.
 * Internal to the Country module.
 */
#[AutoconfigureTag(self::TAG)]
interface UnitWords
{
    public const string TAG = 'foresi.country.unit_words';

    /**
     * @param string $unit in lower case, trimmed, without a final dot
     *
     * @return string|null null when it is no word of this language for a unit
     */
    public function code(string $unit): ?string;
}
