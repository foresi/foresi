<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Identity\Application\Provider;

use Foresi\Shared\Contract\Operation\Field;
use Foresi\Shared\Contract\Operation\Operation;

/**
 * A sign-in provider turned off, as on the Sign-in providers settings page (ADR 0060).
 * Turned off, it signs no one in; the people who sign in only through it are
 * returned, so the owner knows whom it leaves with "Forgot password" only.
 */
#[Operation(
    name: 'identity.sign_in_providers.disable',
    method: 'POST',
    path: '/api/v1/sign-in-providers/{providerId}/disable',
    tool: 'foresi_disable_sign_in_provider',
    scope: 'people:write',
    title: 'Turn off a sign-in provider',
    description: 'Turns off a sign-in provider from foresi_list_sign_in_providers, as Settings > Sign-in providers does: its button leaves the sign-in page and it signs no one in; the accounts linked through it stay linked, so foresi_enable_sign_in_provider lets them in again. '
        .'affected_people names the people who sign in only through it, with no password and no passkey: while it is off they set a first password with "Forgot password" on the sign-in page, so tell the owner who they are. Turning off a provider that is off changes nothing. Only the owner of the organisation may do this.',
    response: 'SignInProviderState',
    staffOnly: true,
)]
final readonly class DisableSignInProviderInput
{
    public function __construct(
        #[Field('The id of the sign-in provider.', format: 'uuid')]
        public string $providerId,
    ) {
    }
}
