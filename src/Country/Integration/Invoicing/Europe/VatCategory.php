<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Country\Integration\Invoicing\Europe;

use Foresi\Invoicing\Contract\DocumentLine;
use Foresi\Invoicing\Contract\TaxTreatment;
use Foresi\Invoicing\Contract\VatRegime;

/**
 * A VAT category of EN 16931 (UNCL5305), as Peppol BIS Billing 3.0 takes them.
 */
enum VatCategory: string
{
    case Standard = 'S';
    case ZeroRated = 'Z';
    case Exempt = 'E';
    case ReverseCharge = 'AE';
    case NotSubject = 'O';

    /**
     * A firm that charges no VAT supplies outside VAT. An exempt line is always E: the
     * document does not tell an intra-community supply (K) or an export (G) from it.
     */
    public static function of(DocumentLine $line, VatRegime $regime): self
    {
        if (VatRegime::NonPayer === $regime) {
            return self::NotSubject;
        }

        return match ($line->treatment()) {
            TaxTreatment::Standard => 0 === ($line->rate()?->basisPoints() ?? 0) ? self::ZeroRated : self::Standard,
            TaxTreatment::ReverseCharge => self::ReverseCharge,
            TaxTreatment::Exempt => self::Exempt,
            TaxTreatment::NotApplicable => self::NotSubject,
        };
    }

    /**
     * The rate of a line in this category; a supply outside VAT has none (BR-O-05).
     */
    public function percent(DocumentLine $line): ?string
    {
        return match ($this) {
            self::Standard => $line->rate()?->decimal(),
            self::NotSubject => null,
            default => '0.00',
        };
    }

    /**
     * The code of the CEF VATEX list, for the categories that have one of their own.
     */
    public function exemptionCode(): ?string
    {
        return match ($this) {
            self::ReverseCharge => 'VATEX-EU-AE',
            self::NotSubject => 'VATEX-EU-O',
            default => null,
        };
    }

    /**
     * Why no VAT is charged (BR-E-10, BR-AE-10, BR-O-10); S and Z must not say (BR-S-10, BR-Z-10).
     */
    public function exemptionReason(): ?string
    {
        return match ($this) {
            self::Exempt => 'Exempt from VAT',
            self::ReverseCharge => 'Reverse charge',
            self::NotSubject => 'Not subject to VAT',
            default => null,
        };
    }
}
