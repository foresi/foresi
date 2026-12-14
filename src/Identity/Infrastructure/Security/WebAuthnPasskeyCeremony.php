<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Identity\Infrastructure\Security;

use Foresi\Identity\Application\Passkey\ClaimedCredential;
use Foresi\Identity\Application\Passkey\PasskeyCeremony;
use Foresi\Identity\Application\Passkey\PasskeyChallenge;
use Foresi\Identity\Application\Passkey\PasskeyRefused;
use Foresi\Identity\Application\Passkey\RegisteredCredential;
use Foresi\Identity\Application\Passkey\VerifiedAssertion;
use Foresi\Identity\Domain\Passkey;
use Psr\Clock\ClockInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Serializer\Encoder\JsonEncode;
use Symfony\Component\Serializer\Normalizer\AbstractObjectNormalizer;
use Symfony\Component\Serializer\SerializerInterface;
use Symfony\Component\Uid\Uuid;
use Webauthn\AttestationStatement\AttestationStatementSupportManager;
use Webauthn\AuthenticatorAssertionResponse;
use Webauthn\AuthenticatorAssertionResponseValidator;
use Webauthn\AuthenticatorAttestationResponse;
use Webauthn\AuthenticatorAttestationResponseValidator;
use Webauthn\AuthenticatorSelectionCriteria;
use Webauthn\CeremonyStep\CeremonyStepManagerFactory;
use Webauthn\Counter\CounterChecker;
use Webauthn\CredentialRecord;
use Webauthn\Denormalizer\WebauthnSerializerFactory;
use Webauthn\PublicKeyCredential;
use Webauthn\PublicKeyCredentialCreationOptions;
use Webauthn\PublicKeyCredentialDescriptor;
use Webauthn\PublicKeyCredentialParameters;
use Webauthn\PublicKeyCredentialRequestOptions;
use Webauthn\PublicKeyCredentialRpEntity;
use Webauthn\PublicKeyCredentialUserEntity;
use Webauthn\TrustPath\EmptyTrustPath;

/**
 * The WebAuthn ceremonies on web-auth/webauthn-lib (ADR 0057). The relying
 * party is the instance's own address, DEFAULT_URI: its host is the RP ID and
 * its origin the only one accepted, never the Host header of a request. Plain
 * http is accepted for localhost only. Every ceremony requires user
 * verification, a discoverable credential and no attestation.
 *
 * The state kept in the session is the options themselves with the time they
 * were made; an answer more than PasskeyCeremony::TIMEOUT seconds later is refused.
 */
final readonly class WebAuthnPasskeyCeremony implements PasskeyCeremony
{
    /** ES256 (COSE -7) for Apple, Google and security keys, RS256 (COSE -257) for Windows Hello. */
    private const array ALGORITHMS = [-7, -257];

    private SerializerInterface $serializer;
    private string $rpId;
    private string $origin;

    public function __construct(
        private ClockInterface $clock,
        #[Autowire(env: 'DEFAULT_URI')]
        string $instanceUri,
        #[Autowire(param: 'app.product_name')]
        private string $product,
    ) {
        $this->serializer = new WebauthnSerializerFactory(AttestationStatementSupportManager::create())->create();
        $parts = parse_url($instanceUri);
        $host = \is_array($parts) ? ($parts['host'] ?? '') : '';
        $scheme = \is_array($parts) ? ($parts['scheme'] ?? '') : '';
        $this->rpId = strtolower($host);
        $this->origin = \sprintf('%s://%s%s', strtolower($scheme), $this->rpId, \is_array($parts) && isset($parts['port']) ? ':'.$parts['port'] : '');
    }

    public function registration(string $userHandle, string $email, string $displayName, array $existingCredentialIds): PasskeyChallenge
    {
        $options = PublicKeyCredentialCreationOptions::create(
            PublicKeyCredentialRpEntity::create($this->product, $this->rpId),
            PublicKeyCredentialUserEntity::create($email, self::decode($userHandle), $displayName),
            random_bytes(32),
            array_map(PublicKeyCredentialParameters::createPk(...), self::ALGORITHMS),
            AuthenticatorSelectionCriteria::create(
                userVerification: AuthenticatorSelectionCriteria::USER_VERIFICATION_REQUIREMENT_REQUIRED,
                residentKey: AuthenticatorSelectionCriteria::RESIDENT_KEY_REQUIREMENT_REQUIRED,
            ),
            PublicKeyCredentialCreationOptions::ATTESTATION_CONVEYANCE_PREFERENCE_NONE,
            array_map(static fn (string $id): PublicKeyCredentialDescriptor => PublicKeyCredentialDescriptor::create(PublicKeyCredentialDescriptor::CREDENTIAL_TYPE_PUBLIC_KEY, self::decode($id)), $existingCredentialIds),
            self::TIMEOUT * 1000,
        );

        return $this->challenge($options);
    }

    public function register(string $state, string $response): RegisteredCredential
    {
        $options = $this->options($state, PublicKeyCredentialCreationOptions::class);
        $attestation = $this->credential($response)->response;
        if (!$attestation instanceof AuthenticatorAttestationResponse) {
            throw PasskeyRefused::notVerified('The answer does not create a passkey.');
        }
        try {
            $record = AuthenticatorAttestationResponseValidator::create($this->steps()->creationCeremony())->check($attestation, $options, $this->rpId);
        } catch (\Exception $invalid) {
            throw PasskeyRefused::notVerified($invalid->getMessage());
        }

        return new RegisteredCredential(
            self::encode($record->publicKeyCredentialId),
            self::encode($record->credentialPublicKey),
            $record->counter,
            array_values(array_filter($record->transports, is_string(...))),
            $record->aaguid->toRfc4122(),
            true === $record->backupEligible,
            true === $record->backupStatus,
        );
    }

    public function signIn(): PasskeyChallenge
    {
        return $this->challenge(PublicKeyCredentialRequestOptions::create(
            random_bytes(32),
            $this->rpId,
            userVerification: PublicKeyCredentialRequestOptions::USER_VERIFICATION_REQUIREMENT_REQUIRED,
            timeout: self::TIMEOUT * 1000,
        ));
    }

    public function claimed(string $response): ClaimedCredential
    {
        $credential = $this->credential($response);
        if (!$credential->response instanceof AuthenticatorAssertionResponse) {
            throw PasskeyRefused::signInFailed();
        }
        $handle = $credential->response->userHandle;

        return new ClaimedCredential(self::encode($credential->rawId), null === $handle || '' === $handle ? null : self::encode($handle));
    }

    public function verify(string $state, string $response, Passkey $passkey, string $userHandle): VerifiedAssertion
    {
        $options = $this->options($state, PublicKeyCredentialRequestOptions::class);
        $assertion = $this->credential($response)->response;
        if (!$assertion instanceof AuthenticatorAssertionResponse) {
            throw PasskeyRefused::signInFailed();
        }
        $record = CredentialRecord::create(
            self::decode($passkey->credentialId()),
            PublicKeyCredentialDescriptor::CREDENTIAL_TYPE_PUBLIC_KEY,
            $passkey->transports(),
            PublicKeyCredentialCreationOptions::ATTESTATION_CONVEYANCE_PREFERENCE_NONE,
            EmptyTrustPath::create(),
            Uuid::fromString($passkey->aaguid()),
            self::decode($passkey->publicKey()),
            self::decode($userHandle),
            $passkey->signCount(),
            backupEligible: $passkey->backupEligible(),
            backupStatus: $passkey->isSynced(),
            uvInitialized: true,
        );
        try {
            $checked = AuthenticatorAssertionResponseValidator::create($this->steps()->requestCeremony())->check($record, $assertion, $options, $this->rpId, self::decode($userHandle));
        } catch (\Exception $invalid) {
            throw PasskeyRefused::notVerified($invalid->getMessage());
        }

        return new VerifiedAssertion($assertion->authenticatorData->signCount, true === $checked->backupStatus);
    }

    /**
     * The checks of both ceremonies: the one origin of the instance, http on localhost only.
     * The counter is not checked here: a counter that does not grow is recorded on the passkey
     * (Passkey::used), not refused.
     */
    private function steps(): CeremonyStepManagerFactory
    {
        if (!str_starts_with($this->origin, 'https://') && 'localhost' !== $this->rpId) {
            throw PasskeyRefused::notVerified('A passkey needs https beyond localhost.');
        }
        $steps = new CeremonyStepManagerFactory();
        $steps->setAllowedOrigins([$this->origin]);
        $steps->setSecuredRelyingPartyId(['localhost']);
        $steps->setCounterChecker(new class implements CounterChecker {
            public function check(CredentialRecord $publicKeyCredentialSource, int $currentCounter): void
            {
            }
        });

        return $steps;
    }

    private function challenge(PublicKeyCredentialCreationOptions|PublicKeyCredentialRequestOptions $options): PasskeyChallenge
    {
        $json = $this->serializer->serialize($options, 'json', [AbstractObjectNormalizer::SKIP_NULL_VALUES => true, JsonEncode::OPTIONS => \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_SLASHES]);

        return new PasskeyChallenge($json, json_encode(['at' => $this->clock->now()->getTimestamp(), 'options' => $json], \JSON_THROW_ON_ERROR));
    }

    /**
     * @template T of PublicKeyCredentialCreationOptions|PublicKeyCredentialRequestOptions
     *
     * @param class-string<T> $class
     *
     * @return T
     *
     * @throws PasskeyRefused
     */
    private function options(string $state, string $class): object
    {
        try {
            $kept = json_decode($state, true, 4, \JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            throw PasskeyRefused::expired();
        }
        if (!\is_array($kept) || !\is_int($kept['at'] ?? null) || !\is_string($kept['options'] ?? null)) {
            throw PasskeyRefused::expired();
        }
        $age = $this->clock->now()->getTimestamp() - $kept['at'];
        if ($age < 0 || $age > self::TIMEOUT) {
            throw PasskeyRefused::expired();
        }
        $options = $this->serializer->deserialize($kept['options'], $class, 'json');
        if (!$options instanceof $class) {
            throw PasskeyRefused::expired();
        }

        return $options;
    }

    /**
     * @throws PasskeyRefused when the browser's answer cannot be read
     */
    private function credential(string $response): PublicKeyCredential
    {
        try {
            return $this->serializer->deserialize($response, PublicKeyCredential::class, 'json');
        } catch (\Exception|\TypeError|\ValueError $unreadable) {
            throw PasskeyRefused::notVerified('The answer of the browser cannot be read: '.$unreadable->getMessage());
        }
    }

    public static function encode(string $bytes): string
    {
        return rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
    }

    public static function decode(string $base64url): string
    {
        $bytes = base64_decode(strtr($base64url, '-_', '+/'), true);

        return false === $bytes ? throw new \InvalidArgumentException('Not base64url.') : $bytes;
    }
}
