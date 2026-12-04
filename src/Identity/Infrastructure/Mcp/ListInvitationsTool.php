<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Identity\Infrastructure\Mcp;

use Foresi\Identity\Application\InvitationRefused;
use Foresi\Identity\Application\ManageInvitations;
use Foresi\Identity\Domain\Invitation;
use Foresi\Identity\Infrastructure\Api\InvitationJson;
use Foresi\Shared\Contract\Mcp\ReadTool;
use Foresi\Shared\Contract\Mcp\StaffOnlyTool;
use Foresi\Shared\Contract\Mcp\ToolOutput;
use Foresi\Shared\Contract\Mcp\ToolRefusal;
use Psr\Clock\ClockInterface;

/**
 * The pending invitations, as GET /api/v1/invitations writes them; the owner's only.
 */
final readonly class ListInvitationsTool implements ReadTool, StaffOnlyTool
{
    public function __construct(private ManageInvitations $invitations, private ClockInterface $clock)
    {
    }

    public function name(): string
    {
        return 'foresi_list_invitations';
    }

    public function title(): string
    {
        return 'List the invitations';
    }

    public function scope(): string
    {
        return 'people:read';
    }

    public function description(): string
    {
        return 'Returns the pending invitations of the organisation, the one that expires first first: each {id, email, name, role, contact_id, language, state, created_at, expires_at}. '
            .'An accepted, revoked or expired invitation is not listed. Send one again with foresi_resend_invitation or revoke it with foresi_revoke_invitation; invite someone with foresi_invite_person. Only the owner of the organisation may do this.';
    }

    public function staffOnly(): bool
    {
        return true;
    }

    public function inputSchema(): array
    {
        return ['type' => 'object', 'properties' => new \stdClass(), 'additionalProperties' => false];
    }

    public function call(array $arguments): ToolOutput
    {
        try {
            $pending = $this->invitations->pending();
        } catch (InvitationRefused $refused) {
            throw ToolRefusal::of($refused);
        }
        $now = $this->clock->now();

        return new ToolOutput(
            ['items' => array_map(static fn (Invitation $invitation): array => InvitationJson::of($invitation, $now), $pending)],
            \sprintf('%d pending invitations.', \count($pending)),
        );
    }
}
