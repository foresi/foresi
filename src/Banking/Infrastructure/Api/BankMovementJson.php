<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Banking\Infrastructure\Api;

use Foresi\Banking\Application\MovementRow;
use Foresi\Shared\Infrastructure\Api\JsonValues;

/**
 * A bank movement as REST and MCP write it (schema BankMovement): snake_case
 * keys, money in minor units with its currency, positive both ways.
 */
final class BankMovementJson
{
    /**
     * @return array<string, mixed>
     */
    public static function row(MovementRow $row): array
    {
        $invoices = [];
        foreach ($row->invoices as $id => $number) {
            $invoices[] = ['id' => $id, 'number' => $number];
        }

        return [
            'id' => $row->id,
            'account_id' => $row->accountId,
            'account' => '' === $row->accountLabel ? $row->accountIban : $row->accountLabel,
            'direction' => $row->direction->value,
            'amount' => JsonValues::money($row->amount),
            'booked_on' => JsonValues::date($row->bookedOn),
            'counter_name' => $row->counterName,
            'counter_account' => $row->counterAccount,
            'variable_symbol' => $row->variableSymbol,
            'message' => $row->message,
            'state' => $row->state->value,
            'unmatched_reason' => $row->reason?->value,
            'trust' => $row->trust->value,
            'markable' => $row->isMarkable(),
            'invoices' => $invoices,
        ];
    }
}
