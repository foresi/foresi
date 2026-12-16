<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Invoicing\Application;

use Foresi\Invoicing\Contract\InvoicingCountry;
use Foresi\Invoicing\Contract\LineInput;
use Foresi\Invoicing\Contract\Percent;
use Foresi\Invoicing\Contract\PriceType;
use Foresi\Invoicing\Contract\TaxTreatment;
use Foresi\Invoicing\Contract\TotalRounding;
use Foresi\Invoicing\Contract\VatRateKind;
use Foresi\Invoicing\Contract\VatRegime;
use Foresi\Invoicing\Domain\DocumentTotals;
use Foresi\Invoicing\Domain\InvoiceCalculator;
use Foresi\Invoicing\Domain\LineValues;

/**
 * Turns typed lines into figures, the one way every path does it, the recount of
 * the form included. The regime comes first: a non-payer's price is the amount,
 * whatever was typed, so a line never shows VAT its totals do not have. A rate
 * comes from the kind on the calendar date of the tax point.
 */
final readonly class LinePricing
{
    public function __construct(private InvoiceCalculator $calculator)
    {
    }

    /**
     * What is left of a line under a regime: a non-payer's line has no VAT at all, and
     * a value that does not belong to the treatment does not stay. A price without a
     * rate is the amount, so how it was meant no longer matters.
     */
    private function normalised(LineInput $line, VatRegime $regime): LineInput
    {
        $treatment = VatRegime::NonPayer === $regime ? TaxTreatment::NotApplicable : $line->treatment;

        return new LineInput(
            trim($line->text),
            $line->quantity,
            $line->unit,
            $line->price,
            $treatment->hasRate() ? $line->priceType : PriceType::WithoutVat,
            $treatment,
            $treatment->hasRate() ? $line->rateKind : null,
            TaxTreatment::ReverseCharge === $treatment && '' !== $line->supplyCode ? $line->supplyCode : null,
            $line->discount,
            $line->deducts,
            $line->source,
            $line->sourceLineId,
        );
    }

    /**
     * @param list<LineInput> $lines
     *
     * @return list<PricedLine>
     *
     * @throws \DomainException   when the country has no rate on that date
     * @throws \OverflowException when an amount does not fit
     */
    public function priced(array $lines, VatRegime $regime, InvoicingCountry $country, \DateTimeImmutable $taxPoint): array
    {
        return array_map(function (LineInput $line) use ($regime, $country, $taxPoint): PricedLine {
            $line = $this->normalised($line, $regime);
            $rate = $this->rate($line, $country, $taxPoint);
            $values = new LineValues($line->price, $line->quantity, $line->priceType, $line->treatment, $rate, $line->discount);

            return new PricedLine($line, $values, $this->calculator->line($values));
        }, $lines);
    }

    /**
     * @param list<PricedLine> $lines
     *
     * @throws \OverflowException when an amount does not fit
     */
    public function totals(array $lines, VatRegime $regime, TotalRounding $rounding, InvoicingCountry $country): DocumentTotals
    {
        return $this->calculator->totals(array_map(static fn (PricedLine $line): LineValues => $line->values, $lines), $regime, $rounding, $country->homeCurrency(), $country->roundsTotalsToWholeUnits());
    }

    private function rate(LineInput $line, InvoicingCountry $country, \DateTimeImmutable $taxPoint): ?Percent
    {
        return $line->rateKind instanceof VatRateKind ? $country->rate($line->rateKind, $taxPoint) : null;
    }
}
