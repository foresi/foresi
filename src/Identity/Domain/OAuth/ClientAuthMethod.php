<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Identity\Domain\OAuth;

/**
 * How an OAuth client proves itself at the token endpoint (RFC 7591, 2): a
 * public client with PKCE alone, or a client that signs a JWT with its private
 * key and publishes the public one (RFC 7523, 2.2; ADR 0036).
 */
enum ClientAuthMethod: string
{
    case None = 'none';
    case PrivateKeyJwt = 'private_key_jwt';
}
