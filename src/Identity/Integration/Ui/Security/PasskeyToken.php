<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Identity\Integration\Ui\Security;

use Symfony\Component\Security\Http\Authenticator\Token\PostAuthenticationToken;

/**
 * A session signed in with a passkey (ADR 0057). The two-factor bundle asks
 * for a code only after the token classes IdentityBundle lists, and this one
 * is not among them: a passkey with user verification is two factors already.
 */
final class PasskeyToken extends PostAuthenticationToken
{
}
