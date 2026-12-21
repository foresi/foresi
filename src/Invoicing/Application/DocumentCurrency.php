<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Invoicing\Application;

use Foresi\Invoicing\Contract\DocumentKind;
use Foresi\Invoicing\Contract\InvoiceInput;
use Foresi\Invoicing\Contract\IssueProblem;
use Foresi\Invoicing\Domain\Invoice;
use Foresi\Shared\Domain\Currency;

/**
 * The currency a save gives a document: an edit keeps the one it was issued in, a
 * correction takes that of the invoice it corrects, and a new document the one it
 * asks for, or the firm's.
 */
final class DocumentCurrency
{
    /**
     * @param Invoice|null $existing  the document being edited
     * @param Invoice|null $corrected the invoice a correction corrects
     */
    public static function of(InvoiceInput $input, ?Invoice $existing, ?Invoice $corrected, Currency $home): Currency
    {
        return $existing?->currency() ?? $corrected?->currency() ?? $input->currency ?? $home;
    }

    /**
     * @return list<IssueProblem>
     */
    public static function problems(InvoiceInput $input, ?Invoice $existing, ?Invoice $corrected, Currency $home): array
    {
        $currency = self::of($input, $existing, $corrected, $home);
        $problems = [];
        if ($input->currency instanceof Currency && $input->currency !== $currency) {
            $problems[] = new IssueProblem('currency', $existing instanceof Invoice ? 'invoice.problem.currency_locked' : 'invoice.problem.currency_of_corrected');
        }
        // An advance and its tax documents on payment take the rate of each payment (§20a(2)), which is not supported yet.
        $kind = $existing?->kind() ?? $input->kind;
        if ($currency !== $home && (DocumentKind::Advance === $kind || DocumentKind::PaymentTaxDocument === $kind)) {
            $problems[] = new IssueProblem('currency', 'invoice.problem.currency_advance');
        }
        if ($currency !== $home && null !== $input->exchangeRate) {
            if ($corrected instanceof Invoice) {
                $problems[] = new IssueProblem('exchangeRate', 'invoice.problem.exchange_rate_of_corrected');
            } elseif (!DocumentRate::typed($input->exchangeRate) instanceof DocumentRate) {
                $problems[] = DocumentRate::invalid();
            }
        }

        return $problems;
    }
}
