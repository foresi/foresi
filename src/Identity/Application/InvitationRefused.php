<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Identity\Application;

use Foresi\Shared\Contract\RefusalKind;
use Foresi\Shared\Contract\Refused;

/**
 * Why an invitation cannot be made, sent or accepted; the reason is the last
 * part of a translation key, and over the API the stable reason of the refusal
 * (ADR 0032).
 */
final class InvitationRefused extends \DomainException implements Refused
{
    public const array REASONS = ['email', 'name', 'role', 'contact', 'member', 'unknown', 'not_pending', 'user_exists', 'other_user', 'owner_only', 'no_accept_page'];

    /** The input field of InvitePersonInput each reason is about. */
    private const array FIELDS = ['email' => 'email', 'name' => 'name', 'role' => 'role', 'contact' => 'contactId', 'member' => 'email'];

    /** What each reason tells an agent, in English. */
    private const array MESSAGES = [
        'email' => 'The e-mail address is not valid.',
        'name' => 'The invitation needs the name of the person.',
        'role' => 'A person is invited as a member or a guest; an owner is never invited.',
        'contact' => 'There is no contact with this id in the address book.',
        'member' => 'This person already belongs to the organisation.',
        'unknown' => 'There is no invitation with this id. Find it with foresi_list_invitations.',
        'not_pending' => 'This invitation was accepted or revoked already: invite the person again.',
        'user_exists' => 'This e-mail address already has an account.',
        'other_user' => 'This invitation is for another account.',
        'owner_only' => 'Only the owner of the organisation invites people and keeps the invitations.',
        'no_accept_page' => 'This installation runs without its screens, so nobody can accept an invitation on it. Its operator adds the person on the command line (bin/console app:user:create) and gives them an API token (app:api-token:issue).',
    ];

    public function __construct(public readonly string $reason)
    {
        if (!\in_array($reason, self::REASONS, true)) {
            throw new \InvalidArgumentException(sprintf('Unknown reason "%s".', $reason));
        }
        parent::__construct(self::MESSAGES[$reason]);
    }

    /**
     * The reason over the API: an unknown invitation is not_found there, as every
     * record no one finds.
     */
    public function reason(): string
    {
        return 'unknown' === $this->reason ? 'not_found' : $this->reason;
    }

    public function kind(): RefusalKind
    {
        return match ($this->reason) {
            'unknown' => RefusalKind::NotFound,
            'owner_only', 'other_user' => RefusalKind::Forbidden,
            'member', 'not_pending', 'user_exists', 'no_accept_page' => RefusalKind::Conflict,
            default => RefusalKind::Invalid,
        };
    }

    public function field(): ?string
    {
        return self::FIELDS[$this->reason] ?? null;
    }

    public function details(): array
    {
        return [];
    }
}
