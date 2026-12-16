<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Identity\Application;

use Foresi\Shared\Contract\Operation\Field;
use Foresi\Shared\Contract\Operation\Operation;

/**
 * An invitation sent again with a new link for another week, as on the People
 * settings page; the old link stops working.
 */
#[Operation(
    name: 'identity.invitations.resend',
    method: 'POST',
    path: '/api/v1/invitations/{invitationId}/resend',
    tool: 'foresi_resend_invitation',
    scope: 'people:write',
    title: 'Send an invitation again',
    description: 'Sends an invitation from foresi_list_invitations again, with a new link that works for another 7 days; the old link stops working. An expired invitation may be sent again; an accepted or revoked one is refused (not_pending), and so is any on an installation without its screens (no_accept_page). '
        .'mailed false means this installation cannot send e-mail: pass link to the person yourself, it is shown only once. Only the owner of the organisation may do this.',
    response: 'IssuedInvitation',
    staffOnly: true,
)]
final readonly class ResendInvitationInput
{
    public function __construct(
        #[Field('The id of the invitation.', format: 'uuid')]
        public string $invitationId,
    ) {
    }
}
