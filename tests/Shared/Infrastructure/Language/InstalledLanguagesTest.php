<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Tests\Shared\Infrastructure\Language;

use Foresi\Shared\Contract\Language\Language;
use Foresi\Shared\Infrastructure\Language\InstalledLanguages;
use PHPUnit\Framework\TestCase;

final class InstalledLanguagesTest extends TestCase
{
    public function testItListsTheLanguagesInTheOrderGiven(): void
    {
        $languages = new InstalledLanguages(['en' => 'English', 'cs' => 'Čeština', 'de' => 'Deutsch'], 'cs');

        self::assertEquals([new Language('en', 'English'), new Language('cs', 'Čeština'), new Language('de', 'Deutsch')], $languages->all());
    }

    public function testItKnowsWhichCodesAreOffered(): void
    {
        $languages = new InstalledLanguages(['en' => 'English', 'cs' => 'Čeština'], 'en');

        self::assertTrue($languages->has('cs'));
        self::assertFalse($languages->has('de'));
        self::assertFalse($languages->has('CS'));
        self::assertFalse($languages->has(''));
    }

    public function testTheDefaultIsOneOfTheLanguages(): void
    {
        self::assertEquals(new Language('cs', 'Čeština'), new InstalledLanguages(['en' => 'English', 'cs' => 'Čeština'], 'cs')->default());
    }

    public function testADefaultThatIsNotOfferedIsRefused(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessageIsOrContains('The default language "de" is not offered.');

        new InstalledLanguages(['en' => 'English'], 'de');
    }

    public function testACodeThatIsNoLanguageCodeIsRefused(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        new InstalledLanguages(['en' => 'English', 'deu' => 'Deutsch'], 'en');
    }
}
