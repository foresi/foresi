<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Tests\Country\Domain;

use Foresi\Country\Domain\PeppolScheme;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Yaml\Yaml;

final class PeppolSchemeTest extends TestCase
{
    /** The EndpointID schemes of Peppol BIS Billing 3.0.22 (rule PEPPOL-EN16931-CL008), each active in the code list v9.8. */
    private const string CODES = '0002 0007 0009 0060 0088 0096 0097 0106 0130 0135 0142 0151 0158 0183 0184 0188 0190 0191 0192 0195 0196 0198 0199 0200 0201 0204 0208 0209 0210 0211 0216 0218 0221 0225 0230 0235 0240 0242 0244 0245 0246 0248 9910 9913 9914 9915 9918 9919 9920 9922 9923 9924 9925 9926 9927 9928 9929 9930 9931 9932 9933 9934 9935 9936 9937 9938 9939 9940 9941 9942 9943 9944 9945 9946 9947 9948 9949 9950 9951 9952 9953 9957 9959';

    public function testTheSchemesAreTheOnesBisAccepts(): void
    {
        $options = new \ReflectionClassConstant(PeppolScheme::class, 'OPTIONS')->getValue();
        self::assertIsArray($options);
        self::assertSame(explode(' ', self::CODES), array_map(strval(...), array_keys($options)));
    }

    public function testEverySchemeHasALabelWithItsCodeInBothLanguages(): void
    {
        foreach (['en', 'cs'] as $locale) {
            $messages = Yaml::parseFile(__DIR__.'/../../../src/Country/translations/messages+intl-icu.'.$locale.'.yaml');
            self::assertIsArray($messages);
            $labels = $messages;
            foreach (['country', 'peppol', 'scheme'] as $key) {
                $labels = $labels[$key] ?? null;
                self::assertIsArray($labels);
            }
            self::assertCount(\count(PeppolScheme::OPTIONS), array_unique(array_filter($labels, \is_string(...))));
            foreach (PeppolScheme::OPTIONS as $code => $key) {
                self::assertSame('country.peppol.scheme.eas_'.$code, $key);
                $label = $labels['eas_'.$code] ?? null;
                self::assertIsString($label);
                self::assertStringEndsWith(' ('.$code.')', $label);
            }
        }
    }

    public function testAKnownScheme(): void
    {
        self::assertTrue(PeppolScheme::isKnown('0088'));
        self::assertTrue(PeppolScheme::isKnown('9929'));
        self::assertFalse(PeppolScheme::isKnown('88'));
        self::assertFalse(PeppolScheme::isKnown('0037'));
        self::assertFalse(PeppolScheme::isKnown(''));
    }

    /**
     * @return iterable<array{string, ?string}>
     */
    public static function vatSchemes(): iterable
    {
        foreach (['CZ' => '9929', 'SK' => '9950', 'AT' => '9914', 'DE' => '9930', 'PL' => '9945', 'HU' => '9910', 'FR' => '9957', 'IT' => '0211', 'NL' => '9944', 'BE' => '9925', 'OM' => '0248', 'SE' => null, 'US' => null, '' => null] as $country => $scheme) {
            yield [$country, $scheme];
        }
    }

    #[DataProvider('vatSchemes')]
    public function testTheSchemeOfACountrysVatNumbers(string $country, ?string $scheme): void
    {
        self::assertSame($scheme, PeppolScheme::ofVatNumber($country));
    }

    public function testEveryVatSchemeIsAnOption(): void
    {
        $schemes = new \ReflectionClassConstant(PeppolScheme::class, 'VAT')->getValue();
        self::assertIsArray($schemes);
        self::assertCount(38, $schemes);
        foreach ($schemes as $country => $scheme) {
            self::assertIsString($scheme);
            self::assertTrue(PeppolScheme::isKnown($scheme));
            $label = PeppolScheme::OPTIONS[$scheme];
            self::assertSame($scheme, PeppolScheme::ofVatNumber((string) $country), $label);
        }
    }
}
