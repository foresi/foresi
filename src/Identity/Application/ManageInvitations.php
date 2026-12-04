<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Identity\Application;

use Foresi\Audit\Application\AuditActor;
use Foresi\Identity\Domain\Invitation;
use Foresi\Identity\Domain\Role;
use Foresi\Identity\Domain\User;
use Foresi\Shared\Contract\Language\Languages;
use Psr\Clock\ClockInterface;

/**
 * The invitations over the API and MCP: the owner invites, lists, sends again
 * and revokes, as on the People settings page, through the same InvitePeople.
 * Only the owner may; a member or a guest is refused with owner_only.
 */
final readonly class ManageInvitations
{
    public function __construct(
        private InvitePeople $inviting,
        private Invitations $invitations,
        private OwnerCheck $owner,
        private UserRepository $users,
        private AuditActor $actor,
        private Languages $languages,
        private ClockInterface $clock,
    ) {
    }

    /**
     * @throws InvitationRefused
     */
    public function invite(InvitePersonInput $input): InvitationIssued
    {
        $this->denyUnlessOwner();
        $role = Role::tryFrom($input->role) ?? throw new InvitationRefused('role');

        return $this->inviting->invite($input->email, $input->name, $role, $input->contactId, $input->language ?? $this->inviterLanguage());
    }

    /**
     * @throws InvitationRefused
     */
    public function resend(ResendInvitationInput $input): InvitationIssued
    {
        $this->denyUnlessOwner();

        return $this->inviting->resend($input->invitationId);
    }

    /**
     * @throws InvitationRefused
     */
    public function revoke(RevokeInvitationInput $input): Invitation
    {
        $this->denyUnlessOwner();
        $this->inviting->revoke($input->invitationId);
        $invitation = $this->invitations->find($input->invitationId);
        \assert($invitation instanceof Invitation, 'InvitePeople refuses an unknown invitation.');

        return $invitation;
    }

    /**
     * @return list<Invitation> the pending invitations, the one that expires first first
     *
     * @throws InvitationRefused
     */
    public function pending(): array
    {
        $this->denyUnlessOwner();

        return $this->invitations->pending($this->clock->now());
    }

    private function denyUnlessOwner(): void
    {
        if (!$this->owner->isOwner()) {
            throw new InvitationRefused('owner_only');
        }
    }

    /**
     * The inviting owner's language, as the invitation form starts with it.
     */
    private function inviterLanguage(): string
    {
        $id = $this->actor->userId();
        $user = null === $id ? null : $this->users->findById($id);

        return $user instanceof User && $this->languages->has($user->locale()) ? $user->locale() : $this->languages->default()->code;
    }
}
