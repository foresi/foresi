<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Identity\Application;

/**
 * The one rule for every new password, wherever it is set: changing it,
 * accepting an invitation, or creating a user on the command line. It follows
 * NIST SP 800-63B rev 4 (§3.1.1.2): a minimum length and no composition rules,
 * a long passphrase is welcome, and a password known from a breach is refused.
 * The minimum is 12 characters when every person must use two-factor sign-in
 * (NIST asks for 8 there) and 15 when a password may be the only factor.
 */
final readonly class PasswordPolicy
{
    public const int MIN_LENGTH_WITH_TWO_FACTOR = 12;
    public const int MIN_LENGTH_SINGLE_FACTOR = 15;
    /** The longest password the hasher takes (Symfony's PasswordHasherInterface::MAX_PASSWORD_LENGTH). */
    public const int MAX_LENGTH = 4096;

    public function __construct(
        private CompromisedPasswords $compromised,
        private bool $twoFactorRequired,
    ) {
    }

    public function minLength(): int
    {
        return $this->twoFactorRequired ? self::MIN_LENGTH_WITH_TWO_FACTOR : self::MIN_LENGTH_SINGLE_FACTOR;
    }

    /**
     * @throws PasswordRefused when the password breaks the rule, with the reason and the new-password field
     */
    public function check(#[\SensitiveParameter] string $password): void
    {
        if (mb_strlen($password) < $this->minLength()) {
            throw PasswordRefused::newPassword(PasswordRefused::TOO_SHORT, \sprintf('A password has at least %d characters.', $this->minLength()));
        }
        if (\strlen($password) > self::MAX_LENGTH) {
            throw PasswordRefused::newPassword(PasswordRefused::TOO_LONG, \sprintf('A password has at most %d characters.', self::MAX_LENGTH));
        }
        // Fail open: an outage of the list must not keep anyone from setting a password.
        if (BreachCheck::Breached === $this->compromised->check($password)) {
            throw PasswordRefused::newPassword(PasswordRefused::COMPROMISED, 'The password is known from a data breach.');
        }
    }
}
