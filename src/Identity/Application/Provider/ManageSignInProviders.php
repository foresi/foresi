<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Identity\Application\Provider;

use Foresi\Identity\Application\OwnerCheck;
use Foresi\Identity\Domain\SignInProvider;
use Foresi\Shared\Application\Sealer;
use Foresi\Shared\Application\SealerUnavailable;
use Psr\Clock\ClockInterface;

/**
 * An owner sets up the providers people may sign in with (ADR 0060). A new
 * provider is checked by reading its configuration, so a mistyped issuer or a
 * directory that does not exist is said at once; the issuer kept is the one the
 * configuration names. The kind and the issuer of a provider stay as they were
 * set up, since the links are made under that issuer: another issuer is another
 * provider. Removing a provider removes every link made through it, and is
 * refused while it is the only way in of someone without a password (WaysIn):
 * the owner turns it off instead, which leaves those people "Forgot password".
 */
final readonly class ManageSignInProviders
{
    public function __construct(
        private SignInProviders $providers,
        private ExternalIdentities $identities,
        private OpenIdProvider $openId,
        private Sealer $sealer,
        private OwnerCheck $owner,
        private WaysIn $waysIn,
        private ClockInterface $clock,
    ) {
    }

    /**
     * @return list<SignInProvider>
     *
     * @throws ProviderRefused
     */
    public function all(): array
    {
        $this->denyUnlessOwner();

        return $this->providers->all();
    }

    /**
     * The providers on the sign-in page and in a person's linked accounts, for everyone.
     *
     * @return list<SignInProvider>
     */
    public function enabled(): array
    {
        return array_values(array_filter($this->providers->all(), static fn (SignInProvider $provider): bool => $provider->isEnabled()));
    }

    /**
     * @throws ProviderRefused
     */
    public function get(string $id): SignInProvider
    {
        $this->denyUnlessOwner();

        return $this->providers->get($id) ?? throw ProviderRefused::notFound();
    }

    /**
     * @throws ProviderRefused
     */
    public function add(SignInProviderInput $input): SignInProvider
    {
        $this->denyUnlessOwner();
        if (\count($this->providers->all()) >= SignInProvider::MAX) {
            throw ProviderRefused::tooMany();
        }
        $name = $this->name($input->name);
        try {
            $discoveryUrl = $input->kind->discoveryUrl($input->issuer);
        } catch (\InvalidArgumentException $invalid) {
            throw ProviderRefused::invalid(ProviderRefused::ISSUER, $invalid->getMessage());
        }
        $clientId = trim($input->clientId);
        if ('' === $clientId || \strlen($clientId) > SignInProvider::CLIENT_ID_MAX_LENGTH) {
            throw ProviderRefused::invalid(ProviderRefused::CLIENT_ID, 'A client ID has 1 to 255 characters.');
        }
        $sealed = $this->seal($input->clientSecret);
        $issuer = $this->issuerAt($discoveryUrl);
        if ($this->providers->byIssuer($issuer) instanceof SignInProvider) {
            throw ProviderRefused::issuerTaken();
        }
        $provider = new SignInProvider($name, $input->kind, $discoveryUrl, $issuer, $clientId, $sealed, $this->clock->now());
        if (!$input->enabled || $input->trustsProviderMfa) {
            $provider->change($name, $clientId, $input->enabled, $input->trustsProviderMfa);
        }
        $this->providers->save($provider);

        return $provider;
    }

    /**
     * Changes the name, the client ID, whether the provider is on and whether its multi-factor
     * sign-in is trusted; a secret given replaces the saved one.
     *
     * @throws ProviderRefused
     */
    public function change(string $id, SignInProviderInput $input): SignInProvider
    {
        $provider = $this->get($id);
        $name = $this->name($input->name);
        try {
            $provider->change($name, $input->clientId, $input->enabled, $input->trustsProviderMfa);
        } catch (\InvalidArgumentException $invalid) {
            throw ProviderRefused::invalid(ProviderRefused::CLIENT_ID, $invalid->getMessage());
        }
        if ('' !== trim($input->clientSecret)) {
            $provider->replaceSecret($this->seal($input->clientSecret));
        }
        $this->providers->save($provider);

        return $provider;
    }

    /**
     * Turns the provider on or off, keeping the rest of it as it is. Off, it signs nobody in:
     * the people it was the only way in for are returned, so the owner is told whom it leaves
     * with "Forgot password" only.
     *
     * @return list<array{id: string, name: string, email: string}> the people who sign in only through it
     *
     * @throws ProviderRefused
     */
    public function turn(string $id, bool $enabled): array
    {
        $provider = $this->get($id);
        if ($provider->isEnabled() !== $enabled) {
            $provider->change($provider->name(), $provider->clientId(), $enabled, $provider->trustsProviderMfa());
            $this->providers->save($provider);
        }

        return $this->waysIn->onlyThrough($provider);
    }

    /**
     * The people without a password or a passkey who sign in only through the provider.
     *
     * @return list<array{id: string, name: string, email: string}>
     *
     * @throws ProviderRefused
     */
    public function onlyThrough(string $id): array
    {
        return $this->waysIn->onlyThrough($this->get($id));
    }

    /**
     * @throws ProviderRefused
     */
    public function remove(string $id): SignInProvider
    {
        $provider = $this->get($id);
        $people = $this->waysIn->onlyThrough($provider);
        if ([] !== $people) {
            throw ProviderRefused::onlyWayIn($people);
        }
        $this->identities->removeOfProvider($provider->id());
        $this->providers->remove($provider);

        return $provider;
    }

    /**
     * The issuer the configuration names. It must be an https address on the host the
     * configuration came from, so a provider cannot speak for another one.
     *
     * @throws ProviderRefused
     */
    private function issuerAt(string $discoveryUrl): string
    {
        $issuer = $this->openId->issuerAt($discoveryUrl);
        try {
            $usable = SignInProvider::usableIssuer($issuer);
        } catch (\InvalidArgumentException) {
            throw ProviderRefused::unreachable('it names no usable issuer');
        }
        if (str_contains($usable, '{') || strtolower((string) parse_url($usable, \PHP_URL_HOST)) !== strtolower((string) parse_url($discoveryUrl, \PHP_URL_HOST))) {
            throw ProviderRefused::unreachable('it names an issuer on another address');
        }

        return $usable;
    }

    /**
     * @throws ProviderRefused
     */
    private function name(string $name): string
    {
        try {
            return SignInProvider::usableName($name);
        } catch (\InvalidArgumentException $invalid) {
            throw ProviderRefused::invalid(ProviderRefused::NAME, $invalid->getMessage());
        }
    }

    /**
     * @throws ProviderRefused
     */
    private function seal(#[\SensitiveParameter] string $secret): string
    {
        $secret = trim($secret);
        if ('' === $secret) {
            throw ProviderRefused::invalid(ProviderRefused::SECRET, 'A sign-in provider needs its client secret.');
        }
        try {
            return $this->sealer->seal($secret);
        } catch (SealerUnavailable) {
            throw ProviderRefused::sealingUnavailable();
        }
    }

    /**
     * @throws ProviderRefused
     */
    private function denyUnlessOwner(): void
    {
        if (!$this->owner->isOwner()) {
            throw ProviderRefused::notOwner();
        }
    }
}
