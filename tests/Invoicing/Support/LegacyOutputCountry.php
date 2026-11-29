<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Tests\Invoicing\Support;

use Foresi\Invoicing\Contract\ElectronicFile;
use Foresi\Invoicing\Contract\InvoicingCountry;
use Foresi\Invoicing\Contract\IssuedDocument;
use Foresi\Invoicing\Contract\Percent;
use Foresi\Invoicing\Contract\TaxTreatment;
use Foresi\Invoicing\Contract\VatRateKind;
use Foresi\Shared\Domain\Currency;

/**
 * A country written for module API 3.0: it still gives its payment code and file
 * through the methods 3.1 deprecated.
 */
final readonly class LegacyOutputCountry implements InvoicingCountry
{
    public function __construct(private InvoicingCountry $inner, private ?string $code, private ?ElectronicFile $file)
    {
    }

    public function supports(string $countryCode): bool
    {
        return $this->inner->supports($countryCode);
    }

    public function homeCurrency(): Currency
    {
        return $this->inner->homeCurrency();
    }

    public function roundsTotalsToWholeUnits(): bool
    {
        return $this->inner->roundsTotalsToWholeUnits();
    }

    public function timezone(): \DateTimeZone
    {
        return $this->inner->timezone();
    }

    public function settlementLimit(Currency $currency): ?int
    {
        return $this->inner->settlementLimit($currency);
    }

    public function rate(VatRateKind $kind, \DateTimeImmutable $on): Percent
    {
        return $this->inner->rate($kind, $on);
    }

    public function noteKey(TaxTreatment $treatment): ?string
    {
        return $this->inner->noteKey($treatment);
    }

    public function supplyCodes(\DateTimeImmutable $on): array
    {
        return $this->inner->supplyCodes($on);
    }

    public function acceptsNumber(string $number): bool
    {
        return $this->inner->acceptsNumber($number);
    }

    public function domesticAccount(string $iban): ?string
    {
        return $this->inner->domesticAccount($iban);
    }

    public function paymentCode(IssuedDocument $document): ?string
    {
        return $this->code;
    }

    public function electronicFile(IssuedDocument $document): ?ElectronicFile
    {
        return $this->file;
    }
}
