<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Identity\Domain;

/**
 * The secret of the link that sets a new password when the person forgot theirs:
 * 32 random bytes, base64url in the link, kept only as its SHA-256 (as
 * EmailChangeToken), so a copy of the database opens no account (OWASP Forgot
 * Password Cheat Sheet: store reset tokens securely).
 */
final class PasswordResetToken
{
    /** The length of 32 bytes in unpadded base64url. */
    public const string PATTERN = '[A-Za-z0-9_-]{43}';

    public static function generate(): string
    {
        return rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
    }

    public static function hash(#[\SensitiveParameter] string $token): string
    {
        return hash('sha256', $token);
    }

    public static function isWellFormed(#[\SensitiveParameter] string $token): bool
    {
        return 1 === preg_match('/^'.self::PATTERN.'$/', $token);
    }
}
