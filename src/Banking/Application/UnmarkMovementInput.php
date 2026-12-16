<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Banking\Application;

use Foresi\Shared\Contract\Operation\Field;
use Foresi\Shared\Contract\Operation\Operation;

/**
 * The mark of a bank movement taken back.
 */
#[Operation(
    name: 'bank.movement.unmark',
    method: 'DELETE',
    path: '/api/v1/bank/movements/{movementId}/mark',
    tool: 'foresi_unmark_bank_movement',
    scope: 'bank_movements:write',
    title: 'Unmark a bank movement',
    description: 'Takes back the mark of a bank movement that is the owner\'s money or an own transfer, including an own transfer found by its counter account when it came in. The movement waits for a pairing again, as when it came in: the automatic pairing looks at it once more and may pair it with the one invoice its variable symbol fits. An outgoing one nothing fits is recorded only. A movement without a mark is refused with not_marked.',
    response: 'BankMovement',
    staffOnly: true,
)]
final readonly class UnmarkMovementInput
{
    public function __construct(
        #[Field('The id of the bank movement, as foresi_search_bank_movements names it.', maxLength: 64)]
        public string $movementId,
    ) {
    }
}
