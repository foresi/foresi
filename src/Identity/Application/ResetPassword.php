<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Identity\Application;

use Foresi\Identity\Domain\PasswordResetToken;
use Foresi\Identity\Domain\Role;
use Foresi\Identity\Domain\User;
use Psr\Clock\ClockInterface;

/**
 * A person who forgot their password sets a new one through a link sent to the
 * address they sign in with (OWASP Forgot Password Cheat Sheet; Symfony's
 * ResetPasswordBundle):
 *
 * - the request answers the same whether an account has the address or not, so
 *   nobody learns who has one; the mail goes out through the queue, so the
 *   answer takes as long either way;
 * - the link holds 32 random bytes, kept only as their SHA-256, works for
 *   PASSWORD_RESET_VALID_MINUTES and once, and a newer request replaces it;
 * - the new password follows the PasswordPolicy, every session ends and the
 *   person gets the notice of a changed password. They are not signed in: they
 *   sign in with the new password and their second factor, so a reset never
 *   bypasses it (ASVS 6.4.3).
 *
 * The throttles, per address and per client, are the caller's: they belong to
 * the request that comes in.
 */
final readonly class ResetPassword
{
    public function __construct(
        private UserRepository $users,
        private MembershipDirectory $memberships,
        private PasswordHashing $hashing,
        private PasswordPolicy $policy,
        private PasswordResetMail $mail,
        private PasswordChangedNotice $notice,
        private ClockInterface $clock,
    ) {
    }

    /**
     * Whether a person can ask for a link here: the installation has the page and sends mail.
     */
    public function available(): bool
    {
        return $this->mail->available() && $this->mail->isConfigured();
    }

    /**
     * Sends the link when an active member signs in with the address; for any
     * other address nothing happens, and the caller answers the same.
     *
     * @throws PasswordResetRefused only for what holds for every address: no page, no mail
     */
    public function request(string $email): void
    {
        if (!$this->mail->available()) {
            throw new PasswordResetRefused(PasswordResetRefused::NO_RESET_PAGE);
        }
        if (!$this->mail->isConfigured()) {
            throw new PasswordResetRefused(PasswordResetRefused::MAIL_UNAVAILABLE);
        }
        $user = $this->users->findByEmail(strtolower(trim($email)));
        // Someone removed from the firm could not sign in with a new password anyway.
        if (!$user instanceof User || !$this->memberships->roleOf($user->id()) instanceof Role) {
            return;
        }
        $token = PasswordResetToken::generate();
        $expiresAt = $this->clock->now()->modify(\sprintf('+%d minutes', User::PASSWORD_RESET_VALID_MINUTES));
        $user->requestPasswordReset(PasswordResetToken::hash($token), $expiresAt);
        $this->users->save($user);
        $this->mail->send($user, $token, $expiresAt);
    }

    /**
     * The person the link sets a password for, while it works.
     */
    public function open(#[\SensitiveParameter] string $token): ?User
    {
        if (!PasswordResetToken::isWellFormed($token)) {
            return null;
        }
        $user = $this->users->findByPasswordResetToken(PasswordResetToken::hash($token));

        return $user instanceof User && $user->passwordResetOpen($this->clock->now()) ? $user : null;
    }

    /**
     * @throws PasswordResetRefused when the link no longer works
     * @throws PasswordRefused      when the new password does not follow the policy
     */
    public function reset(#[\SensitiveParameter] string $token, #[\SensitiveParameter] string $newPassword): User
    {
        $user = $this->open($token) ?? throw new PasswordResetRefused(PasswordResetRefused::LINK_UNKNOWN);
        $this->policy->check($newPassword);
        $now = $this->clock->now();
        $user->resetPassword($this->hashing->hash($newPassword), $now);
        $this->users->save($user);
        $this->notice->send($user, $now);

        return $user;
    }
}
