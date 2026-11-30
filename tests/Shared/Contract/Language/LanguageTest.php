<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Tests\Shared\Contract\Language;

use Foresi\Shared\Contract\Language\Language;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class LanguageTest extends TestCase
{
    public function testALanguageHasItsCodeAndItsOwnName(): void
    {
        $language = new Language('de', 'Deutsch');

        self::assertSame('de', $language->code);
        self::assertSame('Deutsch', $language->nativeName);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function badCodes(): iterable
    {
        yield 'upper case' => ['DE'];
        yield 'three letters' => ['deu'];
        yield 'one letter' => ['d'];
        yield 'regional variant' => ['de-AT'];
        yield 'trailing newline' => ["de\n"];
        yield 'empty' => [''];
    }

    #[DataProvider('badCodes')]
    public function testACodeThatIsNoIso6391CodeIsRefused(string $code): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessageIsOrContains('is not an ISO 639-1 code');

        new Language($code, 'Deutsch');
    }

    public function testALanguageNeedsItsNativeName(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessageIsOrContains('needs its native name');

        new Language('de', "  \t ");
    }
}
