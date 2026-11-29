<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Country\Integration\Invoicing\CzechRepublic;

use Foresi\Country\Integration\Invoicing\Europe\RemittanceAddition;
use Foresi\Invoicing\Contract\IssuedDocument;

/**
 * The variable and constant symbol of a Czech issuer's document in the remittance of
 * a SEPA payment, written as ČNB and ČBA recommend for payments from abroad
 * ("/VS/123/KS/0308", no spaces): the payee's Czech bank puts them in the symbol
 * fields of the statement, and Banking pairs the payment by the variable symbol.
 */
final readonly class CzechPaymentSymbols implements RemittanceAddition
{
    public function for(IssuedDocument $document): ?string
    {
        if ('CZ' !== $document->issuer->address->countryCode) {
            return null;
        }
        $symbols = $this->symbol('VS', $document->variableSymbol, 10).$this->symbol('KS', $document->constantSymbol, 4);

        return '' === $symbols ? null : $symbols;
    }

    private function symbol(string $key, string $value, int $digits): string
    {
        return 1 === preg_match('/^\d{1,'.$digits.'}\z/', $value) ? '/'.$key.'/'.$value : '';
    }
}
