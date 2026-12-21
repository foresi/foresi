<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Invoicing\Application;

use Foresi\ExchangeRate\Contract\ExchangeRates;
use Foresi\ExchangeRate\Contract\RateNotAvailable;
use Foresi\Invoicing\Contract\InvoiceInput;
use Foresi\Invoicing\Domain\Invoice;
use Foresi\Shared\Domain\Currency;

/**
 * Finds the rate a save gives a document in another currency (see DocumentRate).
 *
 * An edit that keeps the rate day keeps the rate, and an edit without a typed rate
 * keeps a typed one: a published rate is looked up again only for a new rate day.
 */
final readonly class DocumentRates
{
    public function __construct(private ExchangeRates $rates)
    {
    }

    /**
     * @param Invoice|null       $existing  the document being edited
     * @param Invoice|null       $corrected the invoice a correction corrects
     * @param \DateTimeImmutable $rateDate  the tax point of a tax document, the issue date of an advance invoice
     *
     * @throws IssueRefused when no rate is published for the day, or a typed one is no rate
     */
    public function of(InvoiceInput $input, Currency $currency, Currency $home, ?Invoice $existing, ?Invoice $corrected, \DateTimeImmutable $rateDate): DocumentRate
    {
        if ($currency === $home) {
            return DocumentRate::home();
        }
        if ($corrected instanceof Invoice) {
            return new DocumentRate($corrected->exchangeRate(), $corrected->exchangeRateDate());
        }
        if (null !== $input->exchangeRate) {
            return DocumentRate::typed($input->exchangeRate) ?? throw new IssueRefused([DocumentRate::invalid()]);
        }
        if ($existing instanceof Invoice && $existing->currency() === $currency) {
            $stored = new DocumentRate($existing->exchangeRate(), $existing->exchangeRateDate());
            $day = $existing->taxPointDate() ?? $existing->issueDate();
            if (!$stored->publishedOn instanceof \DateTimeImmutable || $day->format('Y-m-d') === $rateDate->format('Y-m-d')) {
                return $stored;
            }
        }
        try {
            $published = $this->rates->rateOn($currency->code(), $rateDate);
        } catch (RateNotAvailable) {
            throw new IssueRefused([DocumentRate::unavailable()]);
        }

        return DocumentRate::published($published->rate, $published->amount, $published->publishedOn);
    }
}
