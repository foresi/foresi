<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Identity\Domain\OAuth;

use Doctrine\ORM\Mapping as ORM;

/**
 * The jti of a client assertion that was accepted (RFC 7523, 3): kept until
 * the assertion expires, so that the same assertion is never accepted twice.
 * Rows are written by the store with a single insert that does nothing when
 * the jti is there already.
 */
#[ORM\Entity]
#[ORM\Table(name: 'oauth_client_assertion')]
#[ORM\Index(name: 'idx_oauth_client_assertion_expires', columns: ['expires_at'])]
class UsedClientAssertion
{
    public const int JTI_MAX_LENGTH = 255;

    public function __construct(
        #[ORM\Id]
        #[ORM\Column(name: 'client_id', type: 'guid')]
        private string $clientId,
        #[ORM\Id]
        #[ORM\Column(type: 'string', length: self::JTI_MAX_LENGTH)]
        private string $jti,
        #[ORM\Column(name: 'expires_at', type: 'datetime_immutable')]
        private \DateTimeImmutable $expiresAt,
    ) {
    }

    public function clientId(): string
    {
        return $this->clientId;
    }

    public function jti(): string
    {
        return $this->jti;
    }

    public function expiresAt(): \DateTimeImmutable
    {
        return $this->expiresAt;
    }
}
