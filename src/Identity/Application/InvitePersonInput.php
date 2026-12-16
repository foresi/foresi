<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Identity\Application;

use Foresi\Shared\Application\Language\LanguageCode;
use Foresi\Shared\Contract\Operation\Field;
use Foresi\Shared\Contract\Operation\Operation;

/**
 * The owner invites a person by e-mail, as on the People settings page: the
 * same invitation, the same mail and the same link (InvitePeople).
 */
#[Operation(
    name: 'identity.invitations.create',
    method: 'POST',
    path: '/api/v1/invitations',
    tool: 'foresi_invite_person',
    scope: 'people:write',
    title: 'Invite a person',
    description: 'Invites a person to the organisation by e-mail, such as {"email": "jane@example.com", "name": "Jane Example", "role": "member"}. Foresi e-mails them a link that works for 7 days; they set a password and join with the role. An installation without its screens has no page to accept on, so it refuses (no_accept_page): its operator adds the person on the command line. '
        .'The role is member (one of the team) or guest (someone of another firm who sees only what is shared with them); an owner is never invited. contact_id links the person to the contact they represent, from the address book. language is the language of the e-mail and of their Foresi, the inviting owner\'s when left out. '
        .'A pending invitation of the same address gives way to the new one; someone who already belongs to the organisation is refused (member). '
        .'mailed false means this installation cannot send e-mail: pass link to the person yourself, it is shown only once. Ask the person before you invite someone. Only the owner of the organisation may do this.',
    status: 201,
    response: 'IssuedInvitation',
    staffOnly: true,
)]
final readonly class InvitePersonInput
{
    public const int MAX_LENGTH = 255;

    public function __construct(
        #[Field('The e-mail address the invitation goes to, such as "jane@example.com".', maxLength: self::MAX_LENGTH, format: 'email')]
        public string $email,
        #[Field('The name of the person, such as "Jane Example".', maxLength: self::MAX_LENGTH)]
        public string $name,
        #[Field('member for one of the team, guest for someone of another firm.', enum: ['member', 'guest'])]
        public string $role = 'member',
        #[Field('The id of the contact the person represents, from the address book; none when left out.', format: 'uuid')]
        public ?string $contactId = null,
        #[Field('The language of the e-mail and of the person\'s Foresi; the inviting owner\'s when left out.')]
        #[LanguageCode]
        public ?string $language = null,
    ) {
    }
}
