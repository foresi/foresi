<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Identity\Infrastructure\Api\Operation;

use Foresi\Identity\Application\ManageInvitations;
use Foresi\Identity\Application\RevokeInvitationInput;
use Foresi\Identity\Infrastructure\Api\InvitationJson;
use Foresi\Shared\Contract\Operation\OperationHandler;
use Foresi\Shared\Contract\Operation\OperationOutput;
use Psr\Clock\ClockInterface;

final readonly class RevokeInvitationHandler implements OperationHandler
{
    public function __construct(private ManageInvitations $invitations, private ClockInterface $clock)
    {
    }

    public static function input(): string
    {
        return RevokeInvitationInput::class;
    }

    public function handle(object $input): OperationOutput
    {
        \assert($input instanceof RevokeInvitationInput);
        $invitation = $this->invitations->revoke($input);

        return new OperationOutput(InvitationJson::of($invitation, $this->clock->now()), \sprintf('The invitation of %s is %s.', $invitation->email(), $invitation->state($this->clock->now())->value));
    }
}
