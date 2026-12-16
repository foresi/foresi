<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Identity\Application\Provider;

/**
 * Who the provider says signed in, from an ID token whose signature, issuer,
 * audience, expiry and nonce were checked: the issuer and the subject, the
 * directory on Microsoft Entra ID (tid), and the e-mail for display only.
 */
final readonly class ProviderIdentity
{
    public function __construct(
        public string $issuer,
        public string $subject,
        public ?string $tenantId,
        public ?string $email,
    ) {
    }
}
