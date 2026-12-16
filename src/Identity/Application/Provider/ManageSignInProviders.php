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
 * provider. Removing a provider removes every link made through it.
 */
final readonly class ManageSignInProviders
{
    public function __construct(
        private SignInProviders $providers,
        private ExternalIdentities $identities,
        private OpenIdProvider $openId,
        private Sealer $sealer,
        private OwnerCheck $owner,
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
     * @throws ProviderRefused
     */
    public function remove(string $id): SignInProvider
    {
        $provider = $this->get($id);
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
