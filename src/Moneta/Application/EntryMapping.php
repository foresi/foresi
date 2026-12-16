<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Moneta\Application;

use Foresi\Banking\Contract\ParsedMovement;
use Foresi\Moneta\Application\Api\MonetaEntry;

/**
 * A MONETA entry as the movement Banking takes in.
 */
final class EntryMapping
{
    public static function toParsedMovement(MonetaEntry $entry, string $ownIban): ParsedMovement
    {
        return new ParsedMovement(
            direction: $entry->direction,
            amount: $entry->amount,
            ownAccount: $ownIban,
            counterAccount: $entry->counterAccount,
            counterIban: $entry->counterIban,
            counterName: $entry->counterName,
            bookedOn: $entry->bookedOn,
            variableSymbol: $entry->variableSymbol,
            constantSymbol: $entry->constantSymbol,
            specificSymbol: $entry->specificSymbol,
            message: $entry->message,
            bankReference: $entry->reference,
        );
    }
}
