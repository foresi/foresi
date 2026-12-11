<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Banking\Application;

use Foresi\Banking\Domain\MovementState;

/**
 * What a person marks a movement as, when no invoice is paired with it: money of
 * the owner, from or to their private account, or a transfer between accounts of
 * the firm.
 */
enum MovementMark: string
{
    case OwnerMoney = 'owner_money';
    case OwnTransfer = 'own_transfer';

    public function state(): MovementState
    {
        return match ($this) {
            self::OwnerMoney => MovementState::OwnerMoney,
            self::OwnTransfer => MovementState::OwnTransfer,
        };
    }
}
