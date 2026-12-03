<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Identity\Infrastructure\Api;

use Foresi\Identity\Application\InvitationIssued;
use Foresi\Identity\Domain\Invitation;
use Foresi\Shared\Infrastructure\Api\JsonValues;

/**
 * An invitation as the API and MCP show it (schemas Invitation and
 * IssuedInvitation). The link is shown only when it was not mailed, once, as
 * the People settings page shows it; it is never stored, only its hash.
 */
final readonly class InvitationJson
{
    /**
     * @return array{id: string, email: string, name: string, role: string, contact_id: string|null, language: string, state: string, created_at: string|null, expires_at: string|null}
     */
    public static function of(Invitation $invitation, \DateTimeImmutable $now): array
    {
        return [
            'id' => $invitation->id(),
            'email' => $invitation->email(),
            'name' => $invitation->displayName(),
            'role' => $invitation->role()->value,
            'contact_id' => $invitation->party()?->id(),
            'language' => $invitation->locale(),
            'state' => $invitation->state($now)->value,
            'created_at' => JsonValues::timestamp($invitation->createdAt()),
            'expires_at' => JsonValues::timestamp($invitation->expiresAt()),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public static function issued(InvitationIssued $issued, \DateTimeImmutable $now): array
    {
        return self::of($issued->invitation, $now) + ['mailed' => $issued->mailed, 'link' => $issued->mailed ? null : $issued->link];
    }

    public static function sentence(InvitationIssued $issued): string
    {
        $invitation = $issued->invitation;
        $who = \sprintf('%s <%s> as a %s', $invitation->displayName(), $invitation->email(), $invitation->role()->value);

        return $issued->mailed
            ? \sprintf('Invited %s; the invitation is e-mailed and works for %d days.', $who, Invitation::VALID_DAYS)
            : \sprintf('Invited %s, but this installation cannot send e-mail: pass the link to the person yourself, it is shown only now.', $who);
    }
}
