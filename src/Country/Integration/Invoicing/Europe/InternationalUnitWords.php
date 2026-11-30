<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Country\Integration\Invoicing\Europe;

/**
 * The symbols of the units of measure and their English words.
 */
final readonly class InternationalUnitWords implements UnitWords
{
    private const array CODES = [
        'pc' => 'H87', 'pcs' => 'H87', 'piece' => 'H87', 'pieces' => 'H87',
        's' => 'SEC', 'min' => 'MIN', 'minute' => 'MIN', 'minutes' => 'MIN',
        'h' => 'HUR', 'hr' => 'HUR', 'hrs' => 'HUR', 'hour' => 'HUR', 'hours' => 'HUR',
        'd' => 'DAY', 'day' => 'DAY', 'days' => 'DAY',
        'week' => 'WEE', 'weeks' => 'WEE',
        'month' => 'MON', 'months' => 'MON',
        'year' => 'ANN', 'years' => 'ANN',
        'mg' => 'MGM', 'g' => 'GRM', 'kg' => 'KGM', 't' => 'TNE',
        'mm' => 'MMT', 'cm' => 'CMT', 'm' => 'MTR', 'km' => 'KMT',
        'm2' => 'MTK', 'm²' => 'MTK', 'm3' => 'MTQ', 'm³' => 'MTQ', 'dm3' => 'DMQ', 'dm³' => 'DMQ',
        'ml' => 'MLT', 'l' => 'LTR', 'hl' => 'HLT',
        'kwh' => 'KWH', 'mwh' => 'MWH',
        'set' => 'SET', 'sets' => 'SET', 'pair' => 'PR', 'pairs' => 'PR',
        'page' => 'ZP', 'pages' => 'ZP',
        '%' => 'P1',
    ];

    public function code(string $unit): ?string
    {
        return self::CODES[$unit] ?? null;
    }
}
