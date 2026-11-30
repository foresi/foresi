<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Country\Integration\Invoicing\CzechRepublic;

use Foresi\Country\Integration\Invoicing\Europe\UnitWords;

/**
 * The Czech words for units of measure.
 */
final readonly class CzechUnitWords implements UnitWords
{
    private const array CODES = [
        'ks' => 'H87', 'kus' => 'H87', 'kusy' => 'H87', 'kusů' => 'H87',
        'minuta' => 'MIN', 'minuty' => 'MIN', 'minut' => 'MIN',
        'hod' => 'HUR', 'hodina' => 'HUR', 'hodiny' => 'HUR', 'hodin' => 'HUR',
        'den' => 'DAY', 'dny' => 'DAY', 'dní' => 'DAY', 'dnů' => 'DAY',
        'týden' => 'WEE', 'týdny' => 'WEE', 'týdnů' => 'WEE',
        'měs' => 'MON', 'měsíc' => 'MON', 'měsíce' => 'MON', 'měsíců' => 'MON',
        'rok' => 'ANN', 'roky' => 'ANN', 'roků' => 'ANN', 'let' => 'ANN',
        'sada' => 'SET', 'sady' => 'SET', 'sad' => 'SET',
        'pár' => 'PR', 'páry' => 'PR', 'párů' => 'PR',
        'strana' => 'ZP', 'strany' => 'ZP', 'stran' => 'ZP',
    ];

    public function code(string $unit): ?string
    {
        return self::CODES[$unit] ?? null;
    }
}
