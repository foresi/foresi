<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Tests\Identity\Support;

use Foresi\Identity\Application\Provider\SignInProviders;
use Foresi\Identity\Domain\SignInProvider;

final class InMemorySignInProviders implements SignInProviders
{
    /** @var array<string, SignInProvider> */
    private array $providers = [];

    public function all(): array
    {
        return array_values($this->providers);
    }

    public function get(string $id): ?SignInProvider
    {
        return $this->providers[$id] ?? null;
    }

    public function byIssuer(string $issuer): ?SignInProvider
    {
        foreach ($this->providers as $provider) {
            if ($provider->issuer() === $issuer) {
                return $provider;
            }
        }

        return null;
    }

    public function save(SignInProvider $provider): void
    {
        $this->providers[$provider->id()] = $provider;
    }

    public function remove(SignInProvider $provider): void
    {
        unset($this->providers[$provider->id()]);
    }
}
