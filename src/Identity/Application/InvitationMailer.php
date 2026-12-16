<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Identity\Application;

use Foresi\Identity\Domain\Invitation;
use Foresi\Shared\Application\SystemMailUnavailable;

/**
 * Sends the link of an invitation to the invited person.
 */
interface InvitationMailer
{
    public function isConfigured(): bool;

    /**
     * Whether the installation has the page that accepts an invitation: the screens
     * (the Ui module) do. Without it nobody could accept, or sign in afterwards.
     */
    public function acceptable(): bool;

    /**
     * @throws SystemMailUnavailable when the installation cannot send mail
     */
    public function send(Invitation $invitation, string $token, string $inviter, string $organisation): void;

    /**
     * The absolute link the person opens.
     */
    public function link(string $token): string;
}
