<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Banking\Infrastructure\Api\Operation;

use Foresi\Banking\Application\MarkMovement;
use Foresi\Banking\Application\Query\MovementReads;
use Foresi\Banking\Application\UnmarkMovementInput;
use Foresi\Banking\Infrastructure\Api\BankMovementJson;
use Foresi\Shared\Contract\Operation\OperationHandler;
use Foresi\Shared\Contract\Operation\OperationOutput;

final readonly class UnmarkMovementHandler implements OperationHandler
{
    public function __construct(private MarkMovement $marking, private MovementReads $reads)
    {
    }

    public static function input(): string
    {
        return UnmarkMovementInput::class;
    }

    public function handle(object $input): OperationOutput
    {
        \assert($input instanceof UnmarkMovementInput);
        $paymentId = $this->marking->unmark($input->movementId);

        return new OperationOutput(BankMovementJson::row($this->reads->row($input->movementId)), null === $paymentId ? 'Took the mark back: the bank movement waits for a pairing again.' : 'Took the mark back, and the automatic pairing paired the bank movement.');
    }
}
