<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Identity\Infrastructure\Api\Operation;

use Foresi\Identity\Application\ManageInvitations;
use Foresi\Identity\Application\ResendInvitationInput;
use Foresi\Identity\Infrastructure\Api\InvitationJson;
use Foresi\Shared\Contract\Operation\OperationHandler;
use Foresi\Shared\Contract\Operation\OperationOutput;
use Psr\Clock\ClockInterface;

final readonly class ResendInvitationHandler implements OperationHandler
{
    public function __construct(private ManageInvitations $invitations, private ClockInterface $clock)
    {
    }

    public static function input(): string
    {
        return ResendInvitationInput::class;
    }

    public function handle(object $input): OperationOutput
    {
        \assert($input instanceof ResendInvitationInput);
        $issued = $this->invitations->resend($input);

        return new OperationOutput(InvitationJson::issued($issued, $this->clock->now()), InvitationJson::sentence($issued));
    }
}
