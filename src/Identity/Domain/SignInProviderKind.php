<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Identity\Domain;

/**
 * What an owner set up as a sign-in provider (ADR 0060): any OpenID Connect
 * provider by its issuer, or one of the presets, which know where Google and
 * Microsoft Entra ID publish their configuration.
 */
enum SignInProviderKind: string
{
    case Oidc = 'oidc';
    case Google = 'google';
    case Microsoft = 'microsoft';

    public const string GOOGLE_ISSUER = 'https://accounts.google.com';
    /** Entra ID's issuer of one directory; %s is the directory (tenant) ID or one of its domains. */
    public const string MICROSOFT_ISSUER = 'https://login.microsoftonline.com/%s/v2.0';
    /** Entra ID's names for "any directory", whose tokens carry no single issuer to check. */
    public const array MICROSOFT_SHARED_TENANTS = ['common', 'organizations', 'consumers'];

    /**
     * Where the provider's configuration is read from: the issuer the owner gave for any provider,
     * Google's own, or the directory's on Microsoft Entra ID.
     *
     * @param string $value the issuer for Oidc, the directory for Microsoft, nothing for Google
     *
     * @throws \InvalidArgumentException when the value cannot name a provider
     */
    public function discoveryUrl(string $value): string
    {
        $value = trim($value);

        return match ($this) {
            self::Google => self::GOOGLE_ISSUER,
            self::Microsoft => \sprintf(self::MICROSOFT_ISSUER, self::directory($value)),
            self::Oidc => SignInProvider::usableIssuer($value),
        };
    }

    /**
     * Whether the person who sets the provider up names it by an issuer (any provider) or by a
     * directory (Microsoft); Google needs neither.
     */
    public function asksFor(): ?string
    {
        return match ($this) {
            self::Google => null,
            self::Microsoft => 'directory',
            self::Oidc => 'issuer',
        };
    }

    /**
     * @throws \InvalidArgumentException
     */
    private static function directory(string $directory): string
    {
        if (\in_array(strtolower($directory), self::MICROSOFT_SHARED_TENANTS, true)) {
            throw new \InvalidArgumentException('Name the directory of the firm, not every directory.');
        }
        if (1 !== preg_match('/^[A-Za-z0-9][A-Za-z0-9.-]{0,252}$/', $directory)) {
            throw new \InvalidArgumentException('A directory is its ID or one of its domains.');
        }

        return strtolower($directory);
    }
}
