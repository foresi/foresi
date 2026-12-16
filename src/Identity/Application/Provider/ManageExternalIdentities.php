<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Identity\Application\Provider;

use Foresi\Identity\Application\UserRepository;
use Foresi\Identity\Domain\ExternalIdentity;
use Psr\Clock\ClockInterface;

/**
 * A person's own accounts at sign-in providers (ADR 0060): which are linked,
 * and unlinking one, after which it signs them in no more. Linking is
 * ProviderSignIn's, since it is a trip to the provider. The person is told of
 * an unlinked account by e-mail.
 */
final readonly class ManageExternalIdentities
{
    public function __construct(
        private ExternalIdentities $identities,
        private SignInProviders $providers,
        private UserRepository $users,
        private ExternalIdentityNotice $notice,
        private WaysIn $waysIn,
        private ClockInterface $clock,
    ) {
    }

    /**
     * @return list<ExternalIdentity>
     */
    public function of(string $userId): array
    {
        return $this->identities->of($userId);
    }

    /**
     * @throws ProviderRefused
     */
    public function mine(string $userId, string $identityId): ExternalIdentity
    {
        foreach ($this->identities->of($userId) as $identity) {
            if ($identity->id() === $identityId) {
                return $identity;
            }
        }

        throw ProviderRefused::notFound();
    }

    /**
     * The name of the provider an identity was linked through.
     */
    public function providerName(ExternalIdentity $identity): string
    {
        return $this->providers->get($identity->providerId())?->name() ?? $identity->issuer();
    }

    /**
     * The link is refused when it is the last way in of a person without a password (WaysIn).
     *
     * @throws ProviderRefused
     */
    public function unlink(string $userId, string $identityId): ExternalIdentity
    {
        $user = $this->users->findById($userId) ?? throw ProviderRefused::notFound();
        $identity = $this->mine($userId, $identityId);
        $this->waysIn->denyUnlinkingLast($user, $identity);
        $this->identities->remove($identity);
        $this->notice->send($user, ExternalIdentityChange::Unlinked, $this->providerName($identity), $identity->emailAtLink(), $this->clock->now());

        return $identity;
    }
}
