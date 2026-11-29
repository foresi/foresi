<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Country\Integration\Invoicing\CzechRepublic;

use Foresi\Country\CzechRepublic\Party\CzechBankAccount;
use Foresi\Invoicing\Contract\ElectronicFile;
use Foresi\Invoicing\Contract\InvoicingCountry;
use Foresi\Invoicing\Contract\IssuedDocument;
use Foresi\Invoicing\Contract\Percent;
use Foresi\Invoicing\Contract\TaxTreatment;
use Foresi\Invoicing\Contract\VatRateKind;
use Foresi\Shared\Domain\Currency;

/**
 * The invoicing rules of Czechia.
 */
final readonly class CzechInvoicing implements InvoicingCountry
{
    public function __construct(private CzechVatRates $rates, private CzechSupplyCodes $supplyCodes)
    {
    }

    public function supports(string $countryCode): bool
    {
        return 'CZ' === $countryCode;
    }

    public function homeCurrency(): Currency
    {
        return Currency::of('CZK');
    }

    /**
     * VAT Act §36(5): a total in crowns may be rounded to a whole crown, outside the base and the tax.
     */
    public function roundsTotalsToWholeUnits(): bool
    {
        return true;
    }

    /**
     * Up to 99 haléř in crowns, the coins nobody pays by transfer. Another
     * currency has no such custom.
     */
    public function settlementLimit(Currency $currency): ?int
    {
        return Currency::of('CZK') === $currency ? 99 : null;
    }

    public function timezone(): \DateTimeZone
    {
        return new \DateTimeZone('Europe/Prague');
    }

    public function rate(VatRateKind $kind, \DateTimeImmutable $on): Percent
    {
        return $this->rates->rate($kind, $on);
    }

    public function noteKey(TaxTreatment $treatment): ?string
    {
        return match ($treatment) {
            TaxTreatment::ReverseCharge => 'invoice.pdf.note.reverse_charge',
            TaxTreatment::Exempt => 'invoice.pdf.note.exempt',
            default => null,
        };
    }

    public function supplyCodes(\DateTimeImmutable $on): array
    {
        return $this->supplyCodes->on($on);
    }

    public function acceptsNumber(string $number): bool
    {
        return QrPlatba::canCarry($number);
    }

    public function domesticAccount(string $iban): ?string
    {
        $parts = CzechBankAccount::partsOf($iban);

        return null === $parts ? null : $parts['number'].'/'.$parts['bankCode'];
    }

    /**
     * The QR Platba+F code is a format of its own, SpaydPaymentCode.
     */
    public function paymentCode(IssuedDocument $document): ?string
    {
        return null;
    }

    /**
     * The ISDOC file is a format of its own, IsdocFile.
     */
    public function electronicFile(IssuedDocument $document): ?ElectronicFile
    {
        return null;
    }
}
