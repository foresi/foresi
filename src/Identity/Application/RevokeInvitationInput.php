<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Identity\Application;

use Foresi\Shared\Contract\Operation\Field;
use Foresi\Shared\Contract\Operation\Operation;

/**
 * A pending invitation revoked, as on the People settings page: its link stops
 * working for good.
 */
#[Operation(
    name: 'identity.invitations.revoke',
    method: 'DELETE',
    path: '/api/v1/invitations/{invitationId}',
    tool: 'foresi_revoke_invitation',
    scope: 'people:write',
    title: 'Revoke an invitation',
    description: 'Revokes an invitation from foresi_list_invitations, so its link no longer works; to let the person in later, invite them again with foresi_invite_person. An invitation already accepted stays accepted, and revoking twice changes nothing. '
        .'Only the owner of the organisation may do this.',
    destructive: true,
    response: 'Invitation',
    staffOnly: true,
)]
final readonly class RevokeInvitationInput
{
    public function __construct(
        #[Field('The id of the invitation.', format: 'uuid')]
        public string $invitationId,
    ) {
    }
}
