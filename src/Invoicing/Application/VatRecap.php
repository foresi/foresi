<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Invoicing\Application;

use Foresi\Invoicing\Contract\IssuedDocument;
use Foresi\Invoicing\Contract\RateSummary;
use Foresi\Invoicing\Contract\TaxTreatment;
use Foresi\Shared\Domain\Currency;
use Foresi\Shared\Domain\Money;

/**
 * The VAT of tax documents per treatment and rate, from the rate summaries of their
 * stored lines, in the home currency: a document in another currency gives the
 * summaries it fixed in the home currency when it was saved. An advance invoice is
 * no tax document and adds nothing.
 */
final class VatRecap
{
    /**
     * @param iterable<IssuedDocument> $documents
     *
     * @return list<VatRecapLine> in the order of the treatments, a higher rate first
     */
    public static function of(iterable $documents, Currency $home): array
    {
        /** @var array<string, VatRecapLine> $lines */
        $lines = [];
        foreach ($documents as $document) {
            if (!$document->kind->isTaxDocument()) {
                continue;
            }
            foreach (self::homeSummaries($document, $home) as $summary) {
                $key = implode('|', [$summary->treatment->value, $summary->rate?->basisPoints()]);
                [$base, $vat, $gross] = [$summary->base, $summary->vat, $summary->gross];
                $line = $lines[$key] ?? null;
                $lines[$key] = null === $line
                    ? new VatRecapLine($summary->treatment, $summary->rate, $base, $vat, $gross)
                    : new VatRecapLine($line->treatment, $line->rate, $line->base->plus($base), $line->vat->plus($vat), $line->gross->plus($gross));
            }
        }
        $order = array_flip(array_map(static fn (TaxTreatment $treatment): string => $treatment->value, TaxTreatment::cases()));
        // A higher rate first, so the rates are compared the other way round; a line without one comes after them all.
        usort($lines, static fn (VatRecapLine $one, VatRecapLine $two): int => [$order[$one->treatment->value], $two->rate?->basisPoints() ?? \PHP_INT_MIN] <=> [$order[$two->treatment->value], $one->rate?->basisPoints() ?? \PHP_INT_MIN]);

        return $lines;
    }

    /**
     * @param list<VatRecapLine> $lines
     */
    public static function total(array $lines, Currency $home): VatRecapLine
    {
        $zero = Money::ofMinor(0, $home);
        $total = new VatRecapLine(TaxTreatment::Standard, null, $zero, $zero, $zero);
        foreach ($lines as $line) {
            $total = new VatRecapLine($total->treatment, null, $total->base->plus($line->base), $total->vat->plus($line->vat), $total->gross->plus($line->gross));
        }

        return $total;
    }

    /**
     * The summaries of one document in the home currency, each amount of each summary
     * times the rate, rounded half up to the minor unit: how a document in another
     * currency fixes them when it is saved, which is read from then on.
     *
     * @param list<RateSummary> $summaries
     *
     * @return list<RateSummary>
     */
    public static function converted(array $summaries, string $rate, Currency $home): array
    {
        return array_map(static fn (RateSummary $summary): RateSummary => new RateSummary(
            $summary->treatment,
            $summary->rate,
            self::amount($summary->base, $rate, $home),
            self::amount($summary->vat, $rate, $home),
            self::amount($summary->gross, $rate, $home),
        ), $summaries);
    }

    /**
     * @return list<RateSummary>
     */
    private static function homeSummaries(IssuedDocument $document, Currency $home): array
    {
        if ($document->currency === $home) {
            return $document->summaries;
        }
        $stored = $document->homeSummaries;
        if (null !== $stored && ([] === $stored || $stored[0]->base->currency() === $home)) {
            return $stored;
        }

        return self::converted($document->summaries, $document->exchangeRate, $home);
    }

    private static function amount(Money $amount, string $rate, Currency $home): Money
    {
        return $amount->convertedTo($home, $rate);
    }
}
