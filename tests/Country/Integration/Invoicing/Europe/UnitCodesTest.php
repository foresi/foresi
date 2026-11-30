<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Tests\Country\Integration\Invoicing\Europe;

use Foresi\Country\Integration\Invoicing\CzechRepublic\CzechUnitWords;
use Foresi\Country\Integration\Invoicing\Europe\InternationalUnitWords;
use Foresi\Country\Integration\Invoicing\Europe\UnitCodes;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class UnitCodesTest extends TestCase
{
    /**
     * @return iterable<array{string, string}>
     */
    public static function units(): iterable
    {
        foreach ([
            'H87' => ['pc', 'pcs', 'piece', 'pieces', 'ks', 'ks.', 'kus', 'kusy', 'kusů'],
            'SEC' => ['s'],
            'MIN' => ['min', 'minute', 'minutes', 'minuta', 'minuty', 'minut'],
            'HUR' => ['h', 'H', 'hr', 'hrs', 'hour', 'hours', 'hod', 'hod.', 'Hodina', 'hodiny', 'hodin'],
            'DAY' => ['d', 'day', 'days', 'den', 'dny', 'dní', 'dnů'],
            'WEE' => ['week', 'weeks', 'týden', 'TÝDNY', 'týdnů'],
            'MON' => ['month', 'months', 'měs', 'měs.', 'měsíc', 'měsíce', 'měsíců'],
            'ANN' => ['year', 'years', 'rok', 'roky', 'roků', 'let'],
            'MGM' => ['mg'], 'GRM' => ['g'], 'KGM' => ['kg', ' kg '], 'TNE' => ['t'],
            'MMT' => ['mm'], 'CMT' => ['cm'], 'MTR' => ['m'], 'KMT' => ['km'],
            'MTK' => ['m2', 'm²'], 'MTQ' => ['m3', 'm³'], 'DMQ' => ['dm3', 'dm³'],
            'MLT' => ['ml'], 'LTR' => ['l'], 'HLT' => ['hl'],
            'KWH' => ['kWh'], 'MWH' => ['MWh'],
            'SET' => ['set', 'sets', 'sada', 'sady', 'sad'],
            'PR' => ['pair', 'pairs', 'pár', 'páry', 'párů'],
            'ZP' => ['page', 'pages', 'strana', 'strany', 'stran'],
            'P1' => ['%'],
            'C62' => ['', ' ', '.', 'bottle'],
        ] as $code => $units) {
            foreach ($units as $unit) {
                yield $code.' '.$unit => [$unit, (string) $code];
            }
        }
    }

    #[DataProvider('units')]
    public function testAUnitIsItsCodeOfRecommendation20(string $unit, string $code): void
    {
        self::assertSame($code, new UnitCodes([new InternationalUnitWords(), new CzechUnitWords()])->of($unit));
    }

    public function testTheWordsOfALanguageAreItsOwn(): void
    {
        self::assertSame('C62', new UnitCodes([new InternationalUnitWords()])->of('hodina'));
        self::assertSame('C62', new UnitCodes()->of('kg'));
    }
}
