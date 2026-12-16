<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Identity\Application\Provider;

use Foresi\Identity\Application\Passkey\PasskeyRefused;
use Foresi\Identity\Application\Passkey\Passkeys;
use Foresi\Identity\Application\UserRepository;
use Foresi\Identity\Domain\ExternalIdentity;
use Foresi\Identity\Domain\Passkey;
use Foresi\Identity\Domain\SignInProvider;
use Foresi\Identity\Domain\User;

/**
 * How a person signs in, for a person who has no password (ADR 0060): their
 * passkeys and their accounts at providers that are on. A person with a password
 * always has a way in. Nobody removes the last way in of someone without a
 * password, neither the person, unlinking an account or removing a passkey, nor
 * the owner, removing a provider: they would be left with "Forgot password" only.
 * Turning a provider off stays possible, and says whom it leaves so.
 */
final readonly class WaysIn
{
    public function __construct(
        private UserRepository $users,
        private Passkeys $passkeys,
        private ExternalIdentities $identities,
        private SignInProviders $providers,
    ) {
    }

    /**
     * The providers that are on and that the person's accounts are linked through, the way a
     * person without a password confirms it is them.
     *
     * @return list<SignInProvider>
     */
    public function providersOf(string $userId): array
    {
        $providers = [];
        foreach ($this->identities->of($userId) as $identity) {
            $provider = $this->providers->get($identity->providerId());
            if ($provider instanceof SignInProvider && $provider->isEnabled()) {
                $providers[] = $provider;
            }
        }

        return $providers;
    }

    /**
     * @throws ProviderRefused when the account is the last way in of a person without a password
     */
    public function denyUnlinkingLast(User $user, ExternalIdentity $identity): void
    {
        if ($user->hasPassword() || $this->passkeys->count($user->id()) > 0 || !$this->isWayIn($identity)) {
            return;
        }
        foreach ($this->identities->of($user->id()) as $other) {
            if ($other->id() !== $identity->id() && $this->isWayIn($other)) {
                return;
            }
        }

        throw ProviderRefused::lastWayIn();
    }

    /**
     * @throws PasskeyRefused when the passkey is the last way in of a person without a password
     */
    public function denyRemovingLast(User $user, Passkey $passkey): void
    {
        if ($user->hasPassword() || $this->passkeys->count($user->id()) > 1 || [] !== $this->providersOf($user->id())) {
            return;
        }

        throw PasskeyRefused::lastWayIn();
    }

    /**
     * The people without a password and without a passkey who sign in only through this
     * provider: with it off they have no way in but "Forgot password", and removing it is
     * refused for them. A provider that is off counts as theirs here, since turning it on
     * again lets them in again.
     *
     * @return list<array{id: string, name: string, email: string}>
     */
    public function onlyThrough(SignInProvider $provider): array
    {
        $people = [];
        foreach ($this->identities->ofProvider($provider->id()) as $identity) {
            $user = $this->users->findById($identity->userId());
            if (!$user instanceof User || $user->hasPassword() || $this->passkeys->count($user->id()) > 0) {
                continue;
            }
            foreach ($this->identities->of($user->id()) as $other) {
                if ($other->providerId() !== $provider->id() && $this->isWayIn($other)) {
                    continue 2;
                }
            }
            $people[$user->id()] = ['id' => $user->id(), 'name' => $user->displayName(), 'email' => $user->email()];
        }
        usort($people, static fn (array $a, array $b): int => [$a['name'], $a['email']] <=> [$b['name'], $b['email']]);

        return $people;
    }

    private function isWayIn(ExternalIdentity $identity): bool
    {
        return $this->providers->get($identity->providerId())?->isEnabled() ?? false;
    }
}
