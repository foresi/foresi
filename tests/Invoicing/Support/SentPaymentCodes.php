<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Tests\Invoicing\Support;

/**
 * Reads the payment codes a send stored (invoice_send.payment_codes, a JSON list).
 */
final class SentPaymentCodes
{
    /**
     * The payloads, in their order.
     *
     * @return list<string>
     */
    public static function payloads(mixed $column): array
    {
        if (!\is_string($column)) {
            throw new \UnexpectedValueException('The payment codes of a send are a JSON text.');
        }
        $codes = json_decode($column, true, 4, \JSON_THROW_ON_ERROR);
        if (!\is_array($codes)) {
            throw new \UnexpectedValueException('The payment codes of a send are a list.');
        }

        return array_values(array_map(static fn (mixed $code): string => \is_array($code) && \is_string($code['payload'] ?? null) ? $code['payload'] : throw new \UnexpectedValueException('A payment code has a payload.'), $codes));
    }

    /**
     * The payload of the first code, the one the PDF printed.
     */
    public static function first(mixed $column): string
    {
        return self::payloads($column)[0] ?? throw new \UnexpectedValueException('The send stored no payment code.');
    }
}
