<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Identity\Application\Provider;

use Foresi\Identity\Application\AcceptInvitation;
use Foresi\Identity\Application\InvitationRefused;
use Foresi\Identity\Application\OpenInvitation;
use Foresi\Identity\Application\UserRepository;
use Foresi\Identity\Domain\ExternalIdentity;
use Foresi\Identity\Domain\InvitationState;
use Foresi\Identity\Domain\SignInProvider;
use Foresi\Identity\Domain\User;
use Foresi\Shared\Application\Sealer;
use Foresi\Shared\Application\SealerUnavailable;
use Foresi\Shared\Application\TransactionalWork;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;

/**
 * Signing in with a provider, linking an account there to one's own, and
 * accepting an invitation with one (ADR 0060). Each sends the person to the
 * provider with a new attempt and takes them back with its answer: the attempt
 * must be this session's latest, under ten minutes old and answered with its
 * state, and the provider must vouch for the person with an ID token for this
 * client. A sign-in then finds the linked identity by the provider's issuer and
 * subject, never by e-mail; a link stores it for the signed-in person and tells
 * them by e-mail; an invitation makes the account, without a password, and
 * links it.
 *
 * A sign-in counts as a second factor too only when the owner trusts the
 * provider's multi-factor sign-in and the ID token says the person used it.
 */
final readonly class ProviderSignIn
{
    public function __construct(
        private SignInProviders $providers,
        private ExternalIdentities $identities,
        private UserRepository $users,
        private OpenIdProvider $openId,
        private ExternalIdentityNotice $notice,
        private AcceptInvitation $accepting,
        private TransactionalWork $transaction,
        private Sealer $sealer,
        private ClockInterface $clock,
        private LoggerInterface $logger,
    ) {
    }

    /**
     * @param ?string $userId          the signed-in person, for a link or a confirmation
     * @param ?string $invitationToken the invitation, for accepting one
     *
     * @throws ProviderRefused
     * @throws InvitationRefused when the invitation can no longer be accepted with a provider
     */
    public function begin(string $providerId, AttemptPurpose $purpose, ?string $userId, string $redirectUri, ?string $invitationToken = null): ProviderRedirect
    {
        $provider = $this->enabled($providerId);
        if (AttemptPurpose::Invitation === $purpose) {
            $this->openFor((string) $invitationToken);
        }
        $attempt = AuthorizationAttempt::start($provider->id(), $purpose, $userId, $this->clock->now(), $invitationToken);

        return new ProviderRedirect($this->openId->authorizationUrl($provider, $attempt, $redirectUri), $attempt);
    }

    /**
     * The person the provider's answer signs in.
     *
     * @param array<string, string> $response
     *
     * @throws ProviderRefused
     */
    public function signIn(?AuthorizationAttempt $attempt, array $response, string $redirectUri): ProviderSignedIn
    {
        [$provider, $claims] = $this->answer($attempt, AttemptPurpose::SignIn, $response, $redirectUri);
        $identity = $this->identities->bySubject($claims->issuer, $claims->subject);
        $user = $identity instanceof ExternalIdentity && $identity->providerId() === $provider->id() && $identity->matches($claims->issuer, $claims->subject, $claims->tenantId)
            ? $this->users->findById($identity->userId())
            : null;
        if (!$identity instanceof ExternalIdentity || !$user instanceof User) {
            $this->logger->notice('A provider signed in an account that is linked to no one.', ['provider' => $provider->id()]);

            throw ProviderRefused::notLinked();
        }
        $identity->used($this->clock->now());
        $this->identities->save($identity);

        return new ProviderSignedIn($user, $this->multiFactor($provider, $claims));
    }

    /**
     * Accepts an invitation with the account the provider's answer names: an invitation
     * still open, for someone without an account, and an account at the provider linked to
     * no one. The new account, its membership and the link are made together, or none of
     * them. The account has the invited address, never the provider's, the name the
     * provider gave (else the invitation's) and no password: the person signs in at the
     * provider, and sets a password with "Forgot password" or in their profile if they
     * want one (ADR 0060).
     *
     * @param array<string, string> $response
     *
     * @throws ProviderRefused
     * @throws InvitationRefused when the invitation can no longer be accepted this way
     */
    public function acceptInvitation(?AuthorizationAttempt $attempt, array $response, string $redirectUri): ProviderSignedIn
    {
        [$provider, $claims] = $this->answer($attempt, AttemptPurpose::Invitation, $response, $redirectUri);
        $token = (string) $attempt?->invitationToken;
        $this->openFor($token);
        $now = $this->clock->now();
        $name = mb_substr(trim($claims->name ?? ''), 0, User::MAX_DISPLAY_NAME_LENGTH);

        $user = $this->transaction->run(function () use ($token, $provider, $claims, $name, $now): User {
            if ($this->identities->bySubject($claims->issuer, $claims->subject) instanceof ExternalIdentity) {
                throw ProviderRefused::linkedElsewhere();
            }
            $user = $this->accepting->asNewUser($token, $name, null);
            $identity = new ExternalIdentity($user->id(), $provider->id(), $claims->issuer, $claims->subject, $claims->tenantId, $claims->email, $now);
            $identity->used($now);
            $this->identities->save($identity);

            return $user;
        });

        return new ProviderSignedIn($user, $this->multiFactor($provider, $claims));
    }

    /**
     * The signed-in person confirms it is them by signing in again at a provider their
     * account is linked to: the answer must name that link (ADR 0060).
     *
     * @param array<string, string> $response
     *
     * @throws ProviderRefused
     */
    public function confirm(?AuthorizationAttempt $attempt, array $response, string $redirectUri, string $userId): void
    {
        if ($attempt instanceof AuthorizationAttempt && $attempt->userId !== $userId) {
            throw ProviderRefused::expired();
        }
        [$provider, $claims] = $this->answer($attempt, AttemptPurpose::Confirm, $response, $redirectUri);
        $identity = $this->identities->bySubject($claims->issuer, $claims->subject);
        if (!$identity instanceof ExternalIdentity || $identity->userId() !== $userId || $identity->providerId() !== $provider->id() || !$identity->matches($claims->issuer, $claims->subject, $claims->tenantId)) {
            throw ProviderRefused::notLinked();
        }
        $identity->used($this->clock->now());
        $this->identities->save($identity);
    }

    /**
     * Links the account the provider's answer names to the person who began the attempt.
     *
     * @param array<string, string> $response
     *
     * @throws ProviderRefused
     */
    public function link(?AuthorizationAttempt $attempt, array $response, string $redirectUri, string $userId): ExternalIdentity
    {
        if ($attempt instanceof AuthorizationAttempt && $attempt->userId !== $userId) {
            throw ProviderRefused::expired();
        }
        [$provider, $claims] = $this->answer($attempt, AttemptPurpose::Link, $response, $redirectUri);
        $user = $this->users->findById($userId) ?? throw ProviderRefused::notFound();
        $existing = $this->identities->bySubject($claims->issuer, $claims->subject);
        if ($existing instanceof ExternalIdentity) {
            throw $existing->userId() === $userId ? ProviderRefused::alreadyLinked() : ProviderRefused::linkedElsewhere();
        }
        foreach ($this->identities->of($userId) as $identity) {
            if ($identity->providerId() === $provider->id()) {
                throw ProviderRefused::alreadyLinked();
            }
        }
        $now = $this->clock->now();
        $identity = new ExternalIdentity($userId, $provider->id(), $claims->issuer, $claims->subject, $claims->tenantId, $claims->email, $now);
        $this->identities->save($identity);
        $this->notice->send($user, ExternalIdentityChange::Linked, $provider->name(), $identity->emailAtLink(), $now);

        return $identity;
    }

    /**
     * @param array<string, string> $response
     *
     * @return array{0: SignInProvider, 1: ProviderIdentity}
     *
     * @throws ProviderRefused
     */
    private function answer(?AuthorizationAttempt $attempt, AttemptPurpose $purpose, array $response, string $redirectUri): array
    {
        if (!$attempt instanceof AuthorizationAttempt || $attempt->purpose !== $purpose || $attempt->hasExpired($this->clock->now()) || !$attempt->answers($response['state'] ?? '')) {
            throw ProviderRefused::expired();
        }
        $provider = $this->enabled($attempt->providerId);
        if (isset($response['error'])) {
            $this->logger->notice('A provider answered with an error.', ['provider' => $provider->id(), 'error' => mb_substr($response['error'], 0, 64)]);

            throw 'access_denied' === $response['error'] ? ProviderRefused::cancelled() : ProviderRefused::failed('The provider answered with an error.');
        }
        try {
            $secret = $this->sealer->open($provider->clientSecretSealed());
        } catch (SealerUnavailable) {
            $this->logger->error('The client secret of a sign-in provider could not be opened.', ['provider' => $provider->id()]);

            throw ProviderRefused::failed('The client secret could not be opened.');
        }
        try {
            $claims = $this->openId->identity($provider, $secret, $attempt, $redirectUri, $response);
        } catch (ProviderRefused $refused) {
            $this->logger->notice('A provider\'s answer did not verify.', ['provider' => $provider->id(), 'reason' => $refused->getMessage()]);

            throw ProviderRefused::failed($refused->getMessage());
        }
        if ($claims->issuer !== $provider->issuer()) {
            throw ProviderRefused::failed('The ID token names another issuer.');
        }

        return [$provider, $claims];
    }

    private function multiFactor(SignInProvider $provider, ProviderIdentity $claims): bool
    {
        return $provider->trustsProviderMfa() && $claims->usedMultiFactor();
    }

    /**
     * @throws InvitationRefused
     */
    private function openFor(string $token): OpenInvitation
    {
        $open = $this->accepting->open($token) ?? throw new InvitationRefused('unknown');
        if (InvitationState::Pending !== $open->state) {
            throw new InvitationRefused('not_pending');
        }
        if ($open->hasAccount) {
            throw new InvitationRefused('user_exists');
        }

        return $open;
    }

    /**
     * @throws ProviderRefused
     */
    private function enabled(string $providerId): SignInProvider
    {
        $provider = $this->providers->get($providerId);
        if (!$provider instanceof SignInProvider || !$provider->isEnabled()) {
            throw ProviderRefused::notFound();
        }

        return $provider;
    }
}
