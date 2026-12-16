<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Identity\Application\Provider;

use Foresi\Shared\Contract\Operation\Field;
use Foresi\Shared\Contract\Operation\Operation;

/**
 * A sign-in provider turned on, as on the Sign-in providers settings page (ADR 0060).
 * Turned on, the accounts linked through it sign people in again.
 */
#[Operation(
    name: 'identity.sign_in_providers.enable',
    method: 'POST',
    path: '/api/v1/sign-in-providers/{providerId}/enable',
    tool: 'foresi_enable_sign_in_provider',
    scope: 'people:write',
    title: 'Turn on a sign-in provider',
    description: 'Turns on a sign-in provider from foresi_list_sign_in_providers, as Settings > Sign-in providers does: its button comes back to the sign-in page and the accounts linked through it sign people in again. '
        .'affected_people names the people who sign in only through it. Turning on a provider that is on changes nothing. Only the owner of the organisation may do this.',
    response: 'SignInProviderState',
    staffOnly: true,
)]
final readonly class EnableSignInProviderInput
{
    public function __construct(
        #[Field('The id of the sign-in provider.', format: 'uuid')]
        public string $providerId,
    ) {
    }
}
