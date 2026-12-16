<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Identity\Application;

use Foresi\Identity\Domain\User;

/**
 * The mail with the link that sets a new password, to the address the person
 * signs in with: it proves the mailbox is theirs.
 */
interface PasswordResetMail
{
    /** Without mail the link cannot reach the person, so no reset starts. */
    public function isConfigured(): bool;

    /**
     * Whether the installation has the page the link opens: the screens (the Ui
     * module) do. Without them there is nothing to reset a password on (ADR 0061).
     */
    public function available(): bool;

    public function send(User $user, #[\SensitiveParameter] string $token, \DateTimeImmutable $expiresAt): void;
}
