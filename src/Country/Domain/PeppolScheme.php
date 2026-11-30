<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Country\Domain;

/**
 * The schemes of a Peppol electronic address (EAS, the schemeID of an EndpointID).
 *
 * The codes in the state "active" of the Peppol code list "Participant identifier
 * schemes" v9.8 (2026-11-26, docs.peppol.eu/edelivery/codelists/) that Peppol BIS
 * Billing 3.0.22 accepts too (rule PEPPOL-EN16931-CL008; CEN's BR-CL-25 holds them
 * all). Left out: the active 0205 (no EndpointID in BIS) and 9960 (in neither list).
 */
final class PeppolScheme
{
    /**
     * The translation key of each scheme's label, by its code as it is. PHP keys a
     * code of digits with no leading zero as an int, so read a code as a string.
     */
    public const array OPTIONS = [
        '0002' => 'country.peppol.scheme.eas_0002',
        '0007' => 'country.peppol.scheme.eas_0007',
        '0009' => 'country.peppol.scheme.eas_0009',
        '0060' => 'country.peppol.scheme.eas_0060',
        '0088' => 'country.peppol.scheme.eas_0088',
        '0096' => 'country.peppol.scheme.eas_0096',
        '0097' => 'country.peppol.scheme.eas_0097',
        '0106' => 'country.peppol.scheme.eas_0106',
        '0130' => 'country.peppol.scheme.eas_0130',
        '0135' => 'country.peppol.scheme.eas_0135',
        '0142' => 'country.peppol.scheme.eas_0142',
        '0151' => 'country.peppol.scheme.eas_0151',
        '0158' => 'country.peppol.scheme.eas_0158',
        '0183' => 'country.peppol.scheme.eas_0183',
        '0184' => 'country.peppol.scheme.eas_0184',
        '0188' => 'country.peppol.scheme.eas_0188',
        '0190' => 'country.peppol.scheme.eas_0190',
        '0191' => 'country.peppol.scheme.eas_0191',
        '0192' => 'country.peppol.scheme.eas_0192',
        '0195' => 'country.peppol.scheme.eas_0195',
        '0196' => 'country.peppol.scheme.eas_0196',
        '0198' => 'country.peppol.scheme.eas_0198',
        '0199' => 'country.peppol.scheme.eas_0199',
        '0200' => 'country.peppol.scheme.eas_0200',
        '0201' => 'country.peppol.scheme.eas_0201',
        '0204' => 'country.peppol.scheme.eas_0204',
        '0208' => 'country.peppol.scheme.eas_0208',
        '0209' => 'country.peppol.scheme.eas_0209',
        '0210' => 'country.peppol.scheme.eas_0210',
        '0211' => 'country.peppol.scheme.eas_0211',
        '0216' => 'country.peppol.scheme.eas_0216',
        '0218' => 'country.peppol.scheme.eas_0218',
        '0221' => 'country.peppol.scheme.eas_0221',
        '0225' => 'country.peppol.scheme.eas_0225',
        '0230' => 'country.peppol.scheme.eas_0230',
        '0235' => 'country.peppol.scheme.eas_0235',
        '0240' => 'country.peppol.scheme.eas_0240',
        '0242' => 'country.peppol.scheme.eas_0242',
        '0244' => 'country.peppol.scheme.eas_0244',
        '0245' => 'country.peppol.scheme.eas_0245',
        '0246' => 'country.peppol.scheme.eas_0246',
        '0248' => 'country.peppol.scheme.eas_0248',
        '9910' => 'country.peppol.scheme.eas_9910',
        '9913' => 'country.peppol.scheme.eas_9913',
        '9914' => 'country.peppol.scheme.eas_9914',
        '9915' => 'country.peppol.scheme.eas_9915',
        '9918' => 'country.peppol.scheme.eas_9918',
        '9919' => 'country.peppol.scheme.eas_9919',
        '9920' => 'country.peppol.scheme.eas_9920',
        '9922' => 'country.peppol.scheme.eas_9922',
        '9923' => 'country.peppol.scheme.eas_9923',
        '9924' => 'country.peppol.scheme.eas_9924',
        '9925' => 'country.peppol.scheme.eas_9925',
        '9926' => 'country.peppol.scheme.eas_9926',
        '9927' => 'country.peppol.scheme.eas_9927',
        '9928' => 'country.peppol.scheme.eas_9928',
        '9929' => 'country.peppol.scheme.eas_9929',
        '9930' => 'country.peppol.scheme.eas_9930',
        '9931' => 'country.peppol.scheme.eas_9931',
        '9932' => 'country.peppol.scheme.eas_9932',
        '9933' => 'country.peppol.scheme.eas_9933',
        '9934' => 'country.peppol.scheme.eas_9934',
        '9935' => 'country.peppol.scheme.eas_9935',
        '9936' => 'country.peppol.scheme.eas_9936',
        '9937' => 'country.peppol.scheme.eas_9937',
        '9938' => 'country.peppol.scheme.eas_9938',
        '9939' => 'country.peppol.scheme.eas_9939',
        '9940' => 'country.peppol.scheme.eas_9940',
        '9941' => 'country.peppol.scheme.eas_9941',
        '9942' => 'country.peppol.scheme.eas_9942',
        '9943' => 'country.peppol.scheme.eas_9943',
        '9944' => 'country.peppol.scheme.eas_9944',
        '9945' => 'country.peppol.scheme.eas_9945',
        '9946' => 'country.peppol.scheme.eas_9946',
        '9947' => 'country.peppol.scheme.eas_9947',
        '9948' => 'country.peppol.scheme.eas_9948',
        '9949' => 'country.peppol.scheme.eas_9949',
        '9950' => 'country.peppol.scheme.eas_9950',
        '9951' => 'country.peppol.scheme.eas_9951',
        '9952' => 'country.peppol.scheme.eas_9952',
        '9953' => 'country.peppol.scheme.eas_9953',
        '9957' => 'country.peppol.scheme.eas_9957',
        '9959' => 'country.peppol.scheme.eas_9959',
    ];

    /**
     * The scheme of a country's VAT number, by the country of the address. Its value is
     * the whole number with the country's prefix: every VAT scheme the code list gives
     * a rule or an example for is so (9910 "HU[0-9]{8}", 9914 "ATU12345678", 9944
     * "NL123456789B01", 0211 "IT[0-9]{11}", 0248 "OM[0-9]{10}").
     */
    private const array VAT = [
        'AD' => '9922',
        'AL' => '9923',
        'AT' => '9914',
        'BA' => '9924',
        'BE' => '9925',
        'BG' => '9926',
        'CH' => '9927',
        'CY' => '9928',
        'CZ' => '9929',
        'DE' => '9930',
        'EE' => '9931',
        'ES' => '9920',
        'FR' => '9957',
        'GB' => '9932',
        'GR' => '9933',
        'HR' => '9934',
        'HU' => '9910',
        'IE' => '9935',
        'IT' => '0211',
        'LI' => '9936',
        'LT' => '9937',
        'LU' => '9938',
        'LV' => '9939',
        'MC' => '9940',
        'ME' => '9941',
        'MK' => '9942',
        'MT' => '9943',
        'NL' => '9944',
        'OM' => '0248',
        'PL' => '9945',
        'PT' => '9946',
        'RO' => '9947',
        'RS' => '9948',
        'SI' => '9949',
        'SK' => '9950',
        'SM' => '9951',
        'TR' => '9952',
        'VA' => '9953',
    ];

    private function __construct()
    {
    }

    public static function isKnown(string $code): bool
    {
        return isset(self::OPTIONS[$code]);
    }

    /** The scheme of VAT numbers of a country, null where the list has none. */
    public static function ofVatNumber(string $countryCode): ?string
    {
        return self::VAT[$countryCode] ?? null;
    }
}
