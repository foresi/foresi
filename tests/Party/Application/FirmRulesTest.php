<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Tests\Party\Application;

use Foresi\Party\Application\FirmRules;
use Foresi\Party\Contract\VatPeriodLength;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * The rules of the firm's values, one set for the settings page and the API.
 */
final class FirmRulesTest extends KernelTestCase
{
    private const array VALID = [
        'name' => 'Example s.r.o.',
        'registrationCountry' => 'CZ',
        'registrationNumber' => '27082440',
        'vatStatus' => 'registered',
        'vatPeriodLength' => '',
        'vatValidFrom' => '',
        'vatId' => 'CZ27082440',
        'street' => 'Example Street 1',
        'city' => 'Example City',
        'postalCode' => '110 00',
        'countryCode' => 'CZ',
        'registerEntry' => 'Example register, entry C 1',
    ];

    public function testTheLimitsCountCharactersNotBytes(): void
    {
        $atLimit = $this->rules()->check(['name' => str_repeat('č', 255), 'city' => str_repeat('č', 128), 'registerEntry' => str_repeat('č', 255)] + self::VALID);
        self::assertSame([], $atLimit->problems);
        self::assertNotNull($atLimit->input);

        $over = $this->rules()->check(['name' => str_repeat('č', 256), 'city' => str_repeat('č', 129), 'registerEntry' => str_repeat('č', 256)] + self::VALID);
        self::assertSame(['name' => FirmRules::TOO_LONG, 'city' => FirmRules::TOO_LONG, 'registerEntry' => FirmRules::TOO_LONG], $over->problems);
        self::assertNull($over->input);
    }

    public function testTheProblemsComeInTheOrderOfTheFields(): void
    {
        $check = $this->rules()->check(['name' => '', 'street' => '', 'registrationNumber' => ''] + self::VALID);

        self::assertSame(['name', 'registrationNumber', 'street'], array_keys($check->problems));
        self::assertSame('name', $check->refusal()->field());
        self::assertSame(FirmRules::REQUIRED, $check->refusal()->reason());
        self::assertSame(FirmRules::MESSAGES[FirmRules::REQUIRED], $check->refusal()->getMessage());
    }

    public function testAMissingRegistrationNumberIsTheOnlyProblemOfIt(): void
    {
        $check = $this->rules()->check(['registrationNumber' => '', 'registrationCountry' => 'XX'] + self::VALID);

        self::assertSame(['registrationNumber' => FirmRules::REQUIRED], $check->problems);
    }

    public function testAnUnsupportedCountryIsNotAskedForTheNumber(): void
    {
        $check = $this->rules()->check(['registrationCountry' => 'XX'] + self::VALID);

        self::assertSame(['registrationCountry' => FirmRules::COUNTRY], $check->problems);
        self::assertSame(FirmRules::MESSAGES[FirmRules::COUNTRY], $check->refusal()->getMessage());
    }

    public function testARegisteredPayerFilesByTheMonthUnlessToldOtherwise(): void
    {
        self::assertSame(VatPeriodLength::Month, $this->rules()->check(self::VALID)->input?->vatPeriodLength);
        self::assertSame(VatPeriodLength::Quarter, $this->rules()->check(['vatPeriodLength' => 'quarter'] + self::VALID)->input?->vatPeriodLength);

        $other = $this->rules()->check(['vatStatus' => 'not_registered', 'vatId' => ''] + self::VALID);
        self::assertNotNull($other->input);
        self::assertNull($other->input->vatPeriodLength);
    }

    public function testOnlyARegisteredPayerHasAPeriodLength(): void
    {
        $check = $this->rules()->check(['vatStatus' => 'not_registered', 'vatId' => '', 'vatPeriodLength' => 'quarter'] + self::VALID);

        self::assertSame(['vatPeriodLength' => FirmRules::PERIOD_LENGTH_NOT_ALLOWED], $check->problems);
        self::assertNull($check->input);
    }

    private function rules(): FirmRules
    {
        self::bootKernel();

        return new FirmRules(self::getContainer()->get('test.registration_number_factory'));
    }
}
