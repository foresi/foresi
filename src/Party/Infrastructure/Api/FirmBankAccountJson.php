<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Party\Infrastructure\Api;

use Foresi\Party\Domain\FirmBankAccount;

/**
 * A bank account of the firm as the API shows it (schema FirmBankAccount).
 */
final class FirmBankAccountJson
{
    /**
     * @return array<string, string|bool>
     */
    public static function detail(FirmBankAccount $account): array
    {
        return [
            'id' => $account->id(),
            'iban' => $account->iban(),
            'currency' => $account->currency()->code(),
            'label' => $account->label(),
            'primary' => $account->isPrimary(),
            'archived' => $account->isArchived(),
        ];
    }
}
