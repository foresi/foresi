<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Banking\Infrastructure\Api\Operation;

use Foresi\Banking\Application\MarkMovement;
use Foresi\Banking\Application\MarkMovementInput;
use Foresi\Banking\Application\MovementMark;
use Foresi\Banking\Application\MovementRefused;
use Foresi\Banking\Application\Query\MovementReads;
use Foresi\Banking\Infrastructure\Api\BankMovementJson;
use Foresi\Shared\Contract\Operation\OperationHandler;
use Foresi\Shared\Contract\Operation\OperationOutput;

final readonly class MarkMovementHandler implements OperationHandler
{
    public function __construct(private MarkMovement $marking, private MovementReads $reads)
    {
    }

    public static function input(): string
    {
        return MarkMovementInput::class;
    }

    public function handle(object $input): OperationOutput
    {
        \assert($input instanceof MarkMovementInput);
        $mark = MovementMark::tryFrom($input->mark) ?? throw MovementRefused::invalid('mark_invalid', 'mark', 'The mark is owner_money or own_transfer.');
        $this->marking->mark($input->movementId, $mark);

        return new OperationOutput(BankMovementJson::row($this->reads->row($input->movementId)), MovementMark::OwnerMoney === $mark ? 'Marked the bank movement as the owner\'s money.' : 'Marked the bank movement as a transfer between accounts of the firm.');
    }
}
