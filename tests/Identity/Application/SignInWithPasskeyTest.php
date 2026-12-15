<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Tests\Identity\Application;

use Foresi\Identity\Application\Passkey\PasskeyRefused;
use Foresi\Identity\Application\Passkey\SignInWithPasskey;
use Foresi\Identity\Domain\Passkey;
use Foresi\Identity\Domain\User;
use Foresi\Identity\Infrastructure\Security\WebAuthnPasskeyCeremony;
use Foresi\Tests\Identity\Support\InMemoryPasskeys;
use Foresi\Tests\Identity\Support\InMemoryUsers;
use Foresi\Tests\Identity\Support\SoftwareAuthenticator;
use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;
use Symfony\Component\Clock\MockClock;

/**
 * A passkey signs in its own person, and every failure looks the same, so the
 * answers tell no one which passkeys exist.
 */
final class SignInWithPasskeyTest extends TestCase
{
    private InMemoryPasskeys $passkeys;
    private InMemoryUsers $users;
    private MockClock $clock;
    private WebAuthnPasskeyCeremony $ceremony;
    private User $me;
    private SoftwareAuthenticator $authenticator;
    private Passkey $passkey;

    /** @var list<array{string, string}> level and message */
    public array $logs = [];

    protected function setUp(): void
    {
        $this->clock = new MockClock('2026-12-14 09:00:00');
        $this->ceremony = new WebAuthnPasskeyCeremony($this->clock, 'http://localhost', 'Foresi');
        $this->passkeys = new InMemoryPasskeys();
        $this->me = new User('testing@example.com', 'hash', 'Example Person');
        $this->users = new InMemoryUsers($this->me);
        $this->authenticator = new SoftwareAuthenticator();
        $this->passkey = $this->register($this->me, $this->authenticator);
    }

    public function testThePasskeySignsInItsPersonAndIsMarkedUsed(): void
    {
        $this->authenticator->signCount = 7;
        $this->clock->sleep(30);

        self::assertSame($this->me, $this->signIn());
        self::assertSame(7, $this->passkey->signCount());
        self::assertEquals(new \DateTimeImmutable('2026-12-14 09:00:30'), $this->passkey->lastUsedAt());
        self::assertNull($this->passkey->signCountRegressedAt());
        self::assertSame([], $this->logs);
    }

    public function testACounterThatDidNotGrowStillSignsInAndIsReported(): void
    {
        $this->authenticator->signCount = 7;
        $this->signIn();

        self::assertSame($this->me, $this->signIn());
        self::assertNotNull($this->passkey->signCountRegressedAt());
        self::assertSame('warning', $this->logs[0][0] ?? null);
    }

    public function testAPasskeyThatIsNotStoredSignsNobodyIn(): void
    {
        $this->passkeys->remove($this->passkey);

        $this->assertFails(fn (): mixed => $this->signIn());
    }

    public function testAPasskeyOfAPersonWhoIsGoneSignsNobodyIn(): void
    {
        unset($this->users->users[$this->me->id()]);

        $this->assertFails(fn (): mixed => $this->signIn());
    }

    public function testAnAnswerThatNamesAnotherPersonSignsNobodyIn(): void
    {
        $other = new User('other@example.com', 'hash', 'Other Person');
        $this->users->save($other);
        $this->authenticator->userHandle = WebAuthnPasskeyCeremony::decode($other->webauthnUserHandle());

        $this->assertFails(fn (): mixed => $this->signIn());
    }

    public function testAnAnswerWithoutAPersonSignsNobodyIn(): void
    {
        $this->authenticator->userHandle = '';

        $this->assertFails(fn (): mixed => $this->signIn());
    }

    public function testAnAnswerWithoutUserVerificationSignsNobodyInAndIsLogged(): void
    {
        $this->authenticator->userVerified = false;

        $this->assertFails(fn (): mixed => $this->signIn());
        self::assertNull($this->passkey->lastUsedAt());
        self::assertSame('notice', $this->logs[0][0] ?? null);
    }

    public function testAnAnswerAfterFiveMinutesSaysSo(): void
    {
        $challenge = $this->service()->begin();
        $answer = $this->authenticator->get($challenge->options);
        $this->clock->sleep(301);

        try {
            $this->service()->finish($challenge->state, $answer);
            self::fail('A late answer signed in.');
        } catch (PasskeyRefused $refused) {
            self::assertSame(PasskeyRefused::EXPIRED, $refused->reason());
        }
    }

    public function testAnAnswerThatCannotBeReadSignsNobodyIn(): void
    {
        $this->assertFails(fn (): mixed => $this->service()->finish($this->service()->begin()->state, '{"type":"public-key"}'));
    }

    private function signIn(): User
    {
        $challenge = $this->service()->begin();

        return $this->service()->finish($challenge->state, $this->authenticator->get($challenge->options));
    }

    private function register(User $user, SoftwareAuthenticator $authenticator): Passkey
    {
        $challenge = $this->ceremony->registration($user->webauthnUserHandle(), $user->email(), $user->displayName(), []);
        $credential = $this->ceremony->register($challenge->state, $authenticator->create($challenge->options));
        $passkey = new Passkey($user->id(), 'Laptop', $credential->credentialId, $credential->publicKey, $credential->signCount, $credential->transports, $credential->aaguid, $credential->backupEligible, $credential->backupState, $this->clock->now());
        $this->passkeys->save($passkey);

        return $passkey;
    }

    private function service(): SignInWithPasskey
    {
        $test = $this;
        $logger = new class($test) extends AbstractLogger {
            public function __construct(private readonly SignInWithPasskeyTest $test)
            {
            }

            public function log($level, \Stringable|string $message, array $context = []): void
            {
                $this->test->logs[] = [\is_string($level) ? $level : '', (string) $message];
            }
        };

        return new SignInWithPasskey($this->passkeys, $this->users, $this->ceremony, $this->clock, $logger);
    }

    private function assertFails(\Closure $attempt): void
    {
        try {
            $attempt();
        } catch (PasskeyRefused $refused) {
            self::assertSame(PasskeyRefused::SIGN_IN_FAILED, $refused->reason(), $refused->getMessage());

            return;
        }

        self::fail('The passkey signed someone in.');
    }
}
