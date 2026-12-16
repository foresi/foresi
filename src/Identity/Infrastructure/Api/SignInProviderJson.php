<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Identity\Infrastructure\Api;

use Foresi\Identity\Domain\SignInProvider;

/**
 * A sign-in provider as the API and MCP show it (schemas SignInProvider and
 * SignInProviderState). The client secret is never shown, sealed or not.
 */
final readonly class SignInProviderJson
{
    /**
     * @return array{id: string, name: string, kind: string, issuer: string, enabled: bool, trusts_provider_mfa: bool}
     */
    public static function of(SignInProvider $provider): array
    {
        return [
            'id' => $provider->id(),
            'name' => $provider->name(),
            'kind' => $provider->kind()->value,
            'issuer' => $provider->issuer(),
            'enabled' => $provider->isEnabled(),
            'trusts_provider_mfa' => $provider->trustsProviderMfa(),
        ];
    }

    /**
     * @param list<array{id: string, name: string, email: string}> $people who sign in only through it
     *
     * @return array<string, mixed>
     */
    public static function state(SignInProvider $provider, array $people): array
    {
        return self::of($provider) + ['affected_people' => $people];
    }

    /**
     * @param list<array{id: string, name: string, email: string}> $people
     */
    public static function sentence(SignInProvider $provider, array $people): string
    {
        $state = \sprintf('%s is %s.', $provider->name(), $provider->isEnabled() ? 'on' : 'off');
        if ([] === $people) {
            return $state;
        }
        $names = implode(', ', array_map(static fn (array $person): string => \sprintf('%s <%s>', $person['name'], $person['email']), $people));

        return $provider->isEnabled()
            ? \sprintf('%s It is the only way in of %d people: %s.', $state, \count($people), $names)
            : \sprintf('%s %d people sign in only through it and are left without a way in until they set a first password with "Forgot password" on the sign-in page: %s.', $state, \count($people), $names);
    }
}
