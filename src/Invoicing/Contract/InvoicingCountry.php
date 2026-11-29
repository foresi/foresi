<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Invoicing\Contract;

use Foresi\Shared\Domain\Currency;
use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;

/**
 * What a country decides about a document: its home currency and time zone, its
 * VAT rates by date, how much it writes off on a payment, its legal notes, its
 * supply codes. A country module implements this and is tagged automatically.
 *
 * The payment codes and electronic files of a document are formats of their own
 * (Output\PaymentCodeFormat, Output\ElectronicFileFormat), which any module adds.
 */
#[AutoconfigureTag(self::TAG)]
interface InvoicingCountry
{
    public const string TAG = 'foresi.invoicing.country';

    public function supports(string $countryCode): bool;

    public function homeCurrency(): Currency;

    /**
     * Whether a total in the home currency may be rounded to a whole unit.
     */
    public function roundsTotalsToWholeUnits(): bool;

    public function timezone(): \DateTimeZone;

    /**
     * The most minor units a firm of the country may write off on an invoice in
     * the currency, either way, or null when the country has no such custom.
     */
    public function settlementLimit(Currency $currency): ?int;

    /**
     * @throws \DomainException when the country has no such rate on that date
     */
    public function rate(VatRateKind $kind, \DateTimeImmutable $on): Percent;

    /**
     * The translation key of the statutory note a treatment prints, if it needs one.
     */
    public function noteKey(TaxTreatment $treatment): ?string;

    /**
     * The codes of the supply that the customer taxes, valid on that date.
     *
     * @return list<SupplyCode>
     */
    public function supplyCodes(\DateTimeImmutable $on): array;

    /**
     * Whether a document number can be used here, whatever else issues it.
     */
    public function acceptsNumber(string $number): bool;

    /**
     * The account as people of the country write it, if the IBAN is a domestic one.
     */
    public function domesticAccount(string $iban): ?string;

    /**
     * @deprecated since module API 3.1, removed in 4.0, implement Output\PaymentCodeFormat instead and return null here
     */
    public function paymentCode(IssuedDocument $document): ?string;

    /**
     * @deprecated since module API 3.1, removed in 4.0, implement Output\ElectronicFileFormat instead and return null here
     */
    public function electronicFile(IssuedDocument $document): ?ElectronicFile;
}
