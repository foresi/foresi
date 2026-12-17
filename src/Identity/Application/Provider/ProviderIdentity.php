<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Identity\Application\Provider;

/**
 * Who the provider says signed in, from an ID token whose signature, issuer,
 * audience, expiry and nonce were checked: the issuer and the subject, the
 * directory on Microsoft Entra ID (tid), the e-mail and the name for display
 * only, and how the person signed in there (amr, RFC 8176).
 */
final readonly class ProviderIdentity
{
    /**
     * The methods (RFC 8176) that show a sign-in took more than one factor: multi-factor itself,
     * a one-time code, or a key held in hardware or software. Google seldom sends amr at all.
     */
    public const array MULTI_FACTOR_METHODS = ['mfa', 'otp', 'hwk', 'swk'];

    /**
     * @param list<string> $methods the amr claim, the authentication methods the provider used
     */
    public function __construct(
        public string $issuer,
        public string $subject,
        public ?string $tenantId,
        public ?string $email,
        public ?string $name = null,
        public array $methods = [],
    ) {
    }

    /**
     * Whether the provider says the person used more than one factor.
     */
    public function usedMultiFactor(): bool
    {
        return [] !== array_intersect($this->methods, self::MULTI_FACTOR_METHODS);
    }
}
