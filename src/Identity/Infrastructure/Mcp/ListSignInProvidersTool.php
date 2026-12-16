<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Identity\Infrastructure\Mcp;

use Foresi\Identity\Application\Provider\ManageSignInProviders;
use Foresi\Identity\Application\Provider\ProviderRefused;
use Foresi\Identity\Infrastructure\Api\SignInProviderJson;
use Foresi\Shared\Contract\Mcp\ReadTool;
use Foresi\Shared\Contract\Mcp\StaffOnlyTool;
use Foresi\Shared\Contract\Mcp\ToolOutput;
use Foresi\Shared\Contract\Mcp\ToolRefusal;

/**
 * The sign-in providers, as GET /api/v1/sign-in-providers writes them; the owner's only.
 */
final readonly class ListSignInProvidersTool implements ReadTool, StaffOnlyTool
{
    public function __construct(private ManageSignInProviders $providers)
    {
    }

    public function name(): string
    {
        return 'foresi_list_sign_in_providers';
    }

    public function title(): string
    {
        return 'List the sign-in providers';
    }

    public function scope(): string
    {
        return 'people:read';
    }

    public function description(): string
    {
        return 'Returns the sign-in providers people may sign in with (Google, Microsoft or another OpenID Connect provider), in the order they were added: each {id, name, kind, issuer, enabled, trusts_provider_mfa}. '
            .'Turn one off with foresi_disable_sign_in_provider or on with foresi_enable_sign_in_provider; adding, changing and removing one is done on the screens. Only the owner of the organisation may do this.';
    }

    public function staffOnly(): bool
    {
        return true;
    }

    public function inputSchema(): array
    {
        return ['type' => 'object', 'properties' => new \stdClass(), 'additionalProperties' => false];
    }

    public function call(array $arguments): ToolOutput
    {
        try {
            $providers = $this->providers->all();
        } catch (ProviderRefused $refused) {
            throw ToolRefusal::of($refused);
        }

        return new ToolOutput(['items' => array_map(SignInProviderJson::of(...), $providers)], \sprintf('%d sign-in providers.', \count($providers)));
    }
}
