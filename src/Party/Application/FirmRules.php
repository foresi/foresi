<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Party\Application;

use Foresi\Party\Contract\VatPeriodLength;
use Foresi\Party\Domain\Address;
use Foresi\Party\Domain\InvalidRegistrationNumber;
use Foresi\Party\Domain\InvalidVatId;
use Foresi\Party\Domain\RegistrationNumber;
use Foresi\Party\Domain\VatId;
use Foresi\Party\Domain\VatStatus;
use Foresi\Shared\Domain\Countries;

/**
 * The rules of the firm's own values, one set for the firm settings page and the
 * API: what is required, how long it may be, the supported countries, a valid
 * registration number and VAT ID, and a VAT ID where the VAT status needs one.
 * Every field is checked, so a form shows all its errors at once.
 *
 * @phpstan-type FirmValues array{name: string, registrationCountry: string, registrationNumber: string, vatStatus: string, vatPeriodLength: string, vatValidFrom: string, vatId: string, street: string, city: string, postalCode: string, countryCode: string, registerEntry: string}
 */
final readonly class FirmRules
{
    public const string REQUIRED = 'required';
    public const string TOO_LONG = 'too_long';
    public const string COUNTRY = 'country_unsupported';
    public const string REGISTRATION_NUMBER = 'registration_number_invalid';
    public const string VAT_ID = 'vat_id_invalid';
    public const string VAT_ID_REQUIRED = 'vat_id_required';
    public const string VAT_STATUS = 'vat_status_invalid';
    public const string PERIOD_LENGTH = 'period_length_invalid';
    public const string PERIOD_LENGTH_NOT_ALLOWED = 'period_length_not_allowed';
    public const string DATE = 'date_invalid';

    /** What each reason says to a client of the API. */
    public const array MESSAGES = [
        self::REQUIRED => 'The field is required.',
        self::TOO_LONG => 'The value is too long.',
        self::COUNTRY => 'The country is not supported: send an ISO 3166-1 alpha-2 code of the EU or a neighbouring country, such as CZ or DE.',
        self::REGISTRATION_NUMBER => 'The registration number is not valid for its country.',
        self::VAT_ID => 'The VAT ID is not valid, such as CZ12345678.',
        self::VAT_ID_REQUIRED => 'A registered payer and an identified person need a VAT ID.',
        self::VAT_STATUS => 'A VAT status is registered, not_registered or identified_person.',
        self::PERIOD_LENGTH => 'A VAT period length is month or quarter.',
        self::PERIOD_LENGTH_NOT_ALLOWED => 'Only a registered payer has a VAT period length.',
        self::DATE => 'A day is written in ISO 8601, such as 2026-11-12.',
    ];

    /** The length limits of the columns. */
    public const array LIMITS = ['name' => 255, 'street' => 255, 'city' => 128, 'postalCode' => 32];
    public const int MAX_REGISTER_ENTRY = 255;

    public function __construct(private RegistrationNumberFactory $registrationNumbers)
    {
    }

    /**
     * @param FirmValues $values trimmed, the country codes in upper case
     */
    public function check(array $values): FirmCheck
    {
        $problems = [];
        foreach (self::LIMITS as $field => $max) {
            if ('' === $values[$field]) {
                $problems[$field] = self::REQUIRED;
            } elseif (mb_strlen($values[$field]) > $max) {
                $problems[$field] = self::TOO_LONG;
            }
        }
        if (mb_strlen($values['registerEntry']) > self::MAX_REGISTER_ENTRY) {
            $problems['registerEntry'] = self::TOO_LONG;
        }
        if (!Countries::supports($values['countryCode'])) {
            $problems['countryCode'] = self::COUNTRY;
        }
        $status = VatStatus::tryFrom($values['vatStatus']);
        if (!$status instanceof VatStatus) {
            $problems['vatStatus'] = self::VAT_STATUS;
        }
        $length = $this->periodLength($values['vatPeriodLength'], $status, $problems);
        $validFrom = $this->validFrom($values['vatValidFrom'], $problems);
        $registrationNumber = $this->registrationNumber($values, $problems);
        $vatId = $this->vatId($values['vatId'], $status, $problems);

        if ([] !== $problems || !$registrationNumber instanceof RegistrationNumber || !$status instanceof VatStatus) {
            return new FirmCheck(null, $this->ordered($problems));
        }

        return new FirmCheck(new LegalEntityInput(
            $values['name'],
            $registrationNumber,
            $vatId,
            new Address($values['street'], $values['city'], $values['postalCode'], $values['countryCode']),
            $status,
            $values['registerEntry'],
            $validFrom,
            $length,
        ), []);
    }

    /**
     * @param array<string, string> $problems
     *
     * @return array<string, string> in the order of the fields
     */
    private function ordered(array $problems): array
    {
        $order = ['name', 'registrationCountry', 'registrationNumber', 'vatStatus', 'vatPeriodLength', 'vatValidFrom', 'vatId', 'street', 'city', 'postalCode', 'countryCode', 'registerEntry'];

        return array_filter(array_replace(array_fill_keys($order, ''), $problems), static fn (string $reason): bool => '' !== $reason);
    }

    /**
     * The length of a registered payer's VAT periods: a month unless a quarter is sent.
     *
     * @param array<string, string> $problems
     */
    private function periodLength(string $value, ?VatStatus $status, array &$problems): ?VatPeriodLength
    {
        if ('' === $value) {
            return VatStatus::Registered === $status ? VatPeriodLength::Month : null;
        }
        $length = VatPeriodLength::tryFrom($value);
        if (!$length instanceof VatPeriodLength) {
            $problems['vatPeriodLength'] = self::PERIOD_LENGTH;

            return null;
        }
        if ($status instanceof VatStatus && VatStatus::Registered !== $status) {
            // The length is refused, and so the whole check.
            $problems['vatPeriodLength'] = self::PERIOD_LENGTH_NOT_ALLOWED;
        }

        return $length;
    }

    /**
     * The optional first day of the VAT status of a firm being set up; empty means from the start.
     *
     * @param array<string, string> $problems
     */
    private function validFrom(string $value, array &$problems): ?\DateTimeImmutable
    {
        if ('' === $value) {
            return null;
        }
        $day = \DateTimeImmutable::createFromFormat('!Y-m-d', $value);
        if (false === $day || $day->format('Y-m-d') !== $value) {
            $problems['vatValidFrom'] = self::DATE;

            return null;
        }

        return $day;
    }

    /**
     * @param FirmValues            $values
     * @param array<string, string> $problems
     */
    private function registrationNumber(array $values, array &$problems): ?RegistrationNumber
    {
        if ('' === $values['registrationNumber']) {
            $problems['registrationNumber'] = self::REQUIRED;

            return null;
        }
        if (!Countries::supports($values['registrationCountry'])) {
            $problems['registrationCountry'] = self::COUNTRY;

            return null;
        }

        try {
            return $this->registrationNumbers->create($values['registrationCountry'], $values['registrationNumber']);
        } catch (InvalidRegistrationNumber) {
            $problems['registrationNumber'] = self::REGISTRATION_NUMBER;

            return null;
        }
    }

    /**
     * A non-payer has no VAT ID to show; a payer and an identified person do.
     *
     * @param array<string, string> $problems
     */
    private function vatId(string $value, ?VatStatus $status, array &$problems): ?VatId
    {
        if ('' === $value) {
            if ($status instanceof VatStatus && $status->requiresVatId()) {
                $problems['vatId'] = self::VAT_ID_REQUIRED;
            }

            return null;
        }

        try {
            return VatId::fromString($value);
        } catch (InvalidVatId) {
            $problems['vatId'] = self::VAT_ID;

            return null;
        }
    }
}
