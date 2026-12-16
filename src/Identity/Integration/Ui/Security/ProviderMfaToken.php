<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Identity\Integration\Ui\Security;

use Symfony\Component\Security\Http\Authenticator\Token\PostAuthenticationToken;

/**
 * A session signed in with a sign-in provider whose multi-factor sign-in the
 * owner trusts, and which says the person used it (ADR 0060). The two-factor
 * bundle asks for a code only after the token classes IdentityBundle lists,
 * and this one is not among them; TwoFactorEnforcer does not send it to set up
 * an authenticator app either.
 */
final class ProviderMfaToken extends PostAuthenticationToken
{
}
