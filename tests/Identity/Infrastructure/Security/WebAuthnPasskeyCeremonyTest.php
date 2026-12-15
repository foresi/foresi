<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Tests\Identity\Infrastructure\Security;

use Foresi\Identity\Application\Passkey\PasskeyCeremony;
use Foresi\Identity\Application\Passkey\PasskeyRefused;
use Foresi\Identity\Application\Passkey\RegisteredCredential;
use Foresi\Identity\Domain\Passkey;
use Foresi\Identity\Infrastructure\Security\WebAuthnPasskeyCeremony;
use Foresi\Tests\Identity\Support\SoftwareAuthenticator;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;

/**
 * The WebAuthn ceremonies with the bytes a browser sends: a passkey is created
 * and signs in only from the instance's own origin, with user verification,
 * for the challenge of the session, within five minutes.
 */
final class WebAuthnPasskeyCeremonyTest extends TestCase
{
    private const string HANDLE = 'AAECAwQFBgcICQoLDA0ODxAREhMUFRYXGBkaGxwdHh8';

    private MockClock $clock;
    private WebAuthnPasskeyCeremony $ceremony;

    protected function setUp(): void
    {
        $this->clock = new MockClock('2026-12-14 09:00:00');
        $this->ceremony = new WebAuthnPasskeyCeremony($this->clock, 'http://localhost', 'Foresi');
    }

    public function testTheOptionsAskForADiscoverablePasskeyWithUserVerificationAndNoAttestation(): void
    {
        $options = json_decode($this->ceremony->registration(self::HANDLE, 'person@example.com', 'A Person', ['Y3JlZGVudGlhbA'])->options, true, 16, \JSON_THROW_ON_ERROR);

        self::assertIsArray($options);
        self::assertEquals(['name' => 'Foresi', 'id' => 'localhost'], $options['rp']);
        self::assertEquals(['name' => 'person@example.com', 'id' => self::HANDLE, 'displayName' => 'A Person'], $options['user']);
        self::assertEquals(['userVerification' => 'required', 'residentKey' => 'required', 'requireResidentKey' => true], $options['authenticatorSelection']);
        self::assertSame('none', $options['attestation']);
        self::assertSame([['type' => 'public-key', 'alg' => -7], ['type' => 'public-key', 'alg' => -257]], $options['pubKeyCredParams']);
        self::assertSame([['type' => 'public-key', 'id' => 'Y3JlZGVudGlhbA']], $options['excludeCredentials']);
        self::assertSame(300000, $options['timeout']);
        self::assertIsString($options['challenge']);
        self::assertSame(32, \strlen(WebAuthnPasskeyCeremony::decode($options['challenge'])));
    }

    public function testAPasskeyIsCreatedAndSignsIn(): void
    {
        $authenticator = new SoftwareAuthenticator();
        $credential = $this->register($authenticator);

        self::assertSame($authenticator->credentialIdBase64Url(), $credential->credentialId);
        self::assertSame(['internal', 'hybrid'], $credential->transports);
        self::assertSame('00000000-0000-0000-0000-000000000000', $credential->aaguid);
        self::assertFalse($credential->backupEligible);

        $passkey = $this->passkey($credential);
        $authenticator->signCount = 5;
        $challenge = $this->ceremony->signIn();
        $options = json_decode($challenge->options, true, 16, \JSON_THROW_ON_ERROR);
        self::assertIsArray($options);
        self::assertSame('localhost', $options['rpId']);
        self::assertSame('required', $options['userVerification']);
        self::assertEmpty($options['allowCredentials'] ?? []);
        $answer = $authenticator->get($challenge->options);

        $claimed = $this->ceremony->claimed($answer);
        self::assertSame($credential->credentialId, $claimed->credentialId);
        self::assertSame(self::HANDLE, $claimed->userHandle);
        $assertion = $this->ceremony->verify($challenge->state, $answer, $passkey, self::HANDLE);
        self::assertSame(5, $assertion->signCount);
        self::assertFalse($assertion->backupState);
    }

    public function testASyncedPasskeySaysSo(): void
    {
        $authenticator = new SoftwareAuthenticator();
        $authenticator->synced = true;
        $credential = $this->register($authenticator);

        self::assertTrue($credential->backupEligible);
        self::assertTrue($credential->backupState);
        $challenge = $this->ceremony->signIn();
        self::assertTrue($this->ceremony->verify($challenge->state, $authenticator->get($challenge->options), $this->passkey($credential), self::HANDLE)->backupState);
    }

    public function testAPasskeyWithoutUserVerificationIsNotCreated(): void
    {
        $authenticator = new SoftwareAuthenticator();
        $authenticator->userVerified = false;

        $this->assertRefused(PasskeyRefused::NOT_VERIFIED, fn (): mixed => $this->register($authenticator));
    }

    public function testASignInWithoutUserVerificationIsRefused(): void
    {
        $authenticator = new SoftwareAuthenticator();
        $passkey = $this->passkey($this->register($authenticator));
        $authenticator->userVerified = false;
        $challenge = $this->ceremony->signIn();

        $this->assertRefused(PasskeyRefused::NOT_VERIFIED, fn (): mixed => $this->ceremony->verify($challenge->state, $authenticator->get($challenge->options), $passkey, self::HANDLE));
    }

    public function testAnotherOriginIsRefused(): void
    {
        $authenticator = new SoftwareAuthenticator();
        $authenticator->origin = 'http://localhost:8000';

        $this->assertRefused(PasskeyRefused::NOT_VERIFIED, fn (): mixed => $this->register($authenticator));
    }

    public function testAPasskeyOfAnotherSiteIsRefused(): void
    {
        $authenticator = new SoftwareAuthenticator('phish.example.com');

        $this->assertRefused(PasskeyRefused::NOT_VERIFIED, fn (): mixed => $this->register($authenticator));
    }

    public function testAnAnswerToAnotherChallengeIsRefused(): void
    {
        $authenticator = new SoftwareAuthenticator();
        $passkey = $this->passkey($this->register($authenticator));
        $answered = $this->ceremony->signIn();
        $kept = $this->ceremony->signIn();

        $this->assertRefused(PasskeyRefused::NOT_VERIFIED, fn (): mixed => $this->ceremony->verify($kept->state, $authenticator->get($answered->options), $passkey, self::HANDLE));
    }

    public function testAnotherPersonsPasskeyDoesNotVerify(): void
    {
        $authenticator = new SoftwareAuthenticator();
        $passkey = $this->passkey($this->register($authenticator));
        $other = new SoftwareAuthenticator();
        $this->register($other);
        $challenge = $this->ceremony->signIn();

        // The other key signs, but the stored public key is this passkey's.
        $answer = json_decode($other->get($challenge->options), true, 16, \JSON_THROW_ON_ERROR);
        self::assertIsArray($answer);
        $answer['id'] = $answer['rawId'] = $passkey->credentialId();

        $this->assertRefused(PasskeyRefused::NOT_VERIFIED, fn (): mixed => $this->ceremony->verify($challenge->state, json_encode($answer, \JSON_THROW_ON_ERROR), $passkey, self::HANDLE));
    }

    public function testAnAnswerAfterFiveMinutesIsRefused(): void
    {
        $authenticator = new SoftwareAuthenticator();
        $passkey = $this->passkey($this->register($authenticator));
        $challenge = $this->ceremony->signIn();
        $this->clock->sleep(PasskeyCeremony::TIMEOUT + 1);

        $this->assertRefused(PasskeyRefused::EXPIRED, fn (): mixed => $this->ceremony->verify($challenge->state, $authenticator->get($challenge->options), $passkey, self::HANDLE));
    }

    public function testAStateThatIsNotOneIsRefused(): void
    {
        $this->assertRefused(PasskeyRefused::EXPIRED, fn (): mixed => $this->ceremony->register('', new SoftwareAuthenticator()->create($this->ceremony->registration(self::HANDLE, 'person@example.com', 'A Person', [])->options)));
    }

    public function testAnAnswerThatIsNotJsonIsRefused(): void
    {
        $this->assertRefused(PasskeyRefused::NOT_VERIFIED, fn (): mixed => $this->ceremony->claimed('not json'));
    }

    public function testASignInAnswerCannotCreateAPasskey(): void
    {
        $authenticator = new SoftwareAuthenticator();
        $this->register($authenticator);
        $creation = $this->ceremony->registration(self::HANDLE, 'person@example.com', 'A Person', []);

        $this->assertRefused(PasskeyRefused::NOT_VERIFIED, fn (): mixed => $this->ceremony->register($creation->state, $authenticator->get($creation->options)));
    }

    public function testTheInstanceAddressGivesTheRelyingPartyAndItsPort(): void
    {
        $ceremony = new WebAuthnPasskeyCeremony($this->clock, 'https://Firm.Example.com:8443/', 'Foresi');
        $authenticator = new SoftwareAuthenticator('firm.example.com');
        $authenticator->origin = 'https://firm.example.com:8443';
        $challenge = $ceremony->registration(self::HANDLE, 'person@example.com', 'A Person', []);

        self::assertSame($authenticator->credentialIdBase64Url(), $ceremony->register($challenge->state, $authenticator->create($challenge->options))->credentialId);
    }

    public function testPlainHttpIsRefusedBeyondLocalhost(): void
    {
        $ceremony = new WebAuthnPasskeyCeremony($this->clock, 'http://firm.example.com', 'Foresi');
        $authenticator = new SoftwareAuthenticator('firm.example.com');
        $authenticator->origin = 'http://firm.example.com';
        $challenge = $ceremony->registration(self::HANDLE, 'person@example.com', 'A Person', []);

        $this->assertRefused(PasskeyRefused::NOT_VERIFIED, fn (): mixed => $ceremony->register($challenge->state, $authenticator->create($challenge->options)));
    }

    private function register(SoftwareAuthenticator $authenticator): RegisteredCredential
    {
        $challenge = $this->ceremony->registration(self::HANDLE, 'person@example.com', 'A Person', []);

        return $this->ceremony->register($challenge->state, $authenticator->create($challenge->options));
    }

    private function passkey(RegisteredCredential $credential): Passkey
    {
        return new Passkey('0193e2a4-1111-7000-8000-000000000001', 'Laptop', $credential->credentialId, $credential->publicKey, $credential->signCount, $credential->transports, $credential->aaguid, $credential->backupEligible, $credential->backupState, $this->clock->now());
    }

    private function assertRefused(string $reason, \Closure $attempt): void
    {
        try {
            $attempt();
        } catch (PasskeyRefused $refused) {
            self::assertSame($reason, $refused->reason(), $refused->getMessage());

            return;
        }

        self::fail('The passkey ceremony was not refused.');
    }
}
