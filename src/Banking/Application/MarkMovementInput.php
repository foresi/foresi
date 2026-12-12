<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Banking\Application;

use Foresi\Shared\Contract\Operation\Field;
use Foresi\Shared\Contract\Operation\Operation;

/**
 * A bank movement no invoice is paired with, marked by a person as the owner's
 * money or as a transfer between accounts of the firm.
 */
#[Operation(
    name: 'bank.movement.mark',
    method: 'PUT',
    path: '/api/v1/bank/movements/{movementId}/mark',
    tool: 'foresi_mark_bank_movement',
    scope: 'bank_movements:write',
    title: 'Mark a bank movement',
    description: 'Marks a bank movement that no invoice is paired with, so it stops waiting for a pairing and never pairs. mark owner_money: money of the owner, incoming from their private account (a private deposit) or outgoing to it (a private withdrawal). mark own_transfer: a transfer between two accounts of the firm. Only an unmatched movement, or an outgoing one recorded only, is marked (not_markable otherwise: unpair a paired one first). foresi_unmark_bank_movement takes the mark back. Find the movement with foresi_search_bank_movements.',
    response: 'BankMovement',
    staffOnly: true,
)]
final readonly class MarkMovementInput
{
    public function __construct(
        #[Field('The id of the bank movement, as foresi_search_bank_movements names it.', maxLength: 64)]
        public string $movementId,
        #[Field('owner_money for a private deposit or withdrawal of the owner, own_transfer for a transfer between accounts of the firm.', enum: ['owner_money', 'own_transfer'])]
        public string $mark,
    ) {
    }
}
