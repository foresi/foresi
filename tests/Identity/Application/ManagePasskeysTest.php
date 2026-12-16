<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Tests\Identity\Application;

use Foresi\Identity\Application\Passkey\ManagePasskeys;
use Foresi\Identity\Application\Passkey\PasskeyChange;
use Foresi\Identity\Application\Passkey\PasskeyNotice;
use Foresi\Identity\Application\Passkey\PasskeyRefused;
use Foresi\Identity\Application\Provider\WaysIn;
use Foresi\Identity\Domain\Passkey;
use Foresi\Identity\Domain\User;
use Foresi\Identity\Infrastructure\Security\WebAuthnPasskeyCeremony;
use Foresi\Shared\Contract\RefusalKind;
use Foresi\Tests\Identity\Support\InMemoryExternalIdentities;
use Foresi\Tests\Identity\Support\InMemoryPasskeys;
use Foresi\Tests\Identity\Support\InMemorySignInProviders;
use Foresi\Tests\Identity\Support\InMemoryUsers;
use Foresi\Tests\Identity\Support\SoftwareAuthenticator;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;

/**
 * A person adds, renames and removes their own passkeys, and hears by e-mail
 * of each one added or removed.
 */
final class ManagePasskeysTest extends TestCase
{
    private InMemoryPasskeys $passkeys;
    private InMemoryExternalIdentities $identities;
    private InMemorySignInProviders $providers;
    private InMemoryUsers $users;
    private MockClock $clock;
    private User $me;
    private User $colleague;

    /** @var list<array{string, PasskeyChange, string, \DateTimeImmutable}> */
    public array $notices = [];

    protected function setUp(): void
    {
        $this->passkeys = new InMemoryPasskeys();
        $this->identities = new InMemoryExternalIdentities();
        $this->providers = new InMemorySignInProviders();
        $this->me = new User('testing@example.com', 'hash', 'Example Person');
        $this->colleague = new User('colleague@example.com', 'hash', 'Example Colleague');
        $this->users = new InMemoryUsers($this->me, $this->colleague);
        $this->clock = new MockClock('2026-12-14 09:00:00');
    }

    public function testBeginningMakesThePersonsHandleAndAsksForTheirPasskey(): void
    {
        $options = $this->options($this->service()->begin($this->me->id())->options);

        self::assertSame(1, $this->users->saves);
        self::assertEquals(['name' => 'testing@example.com', 'id' => $this->me->webauthnUserHandle(), 'displayName' => 'Example Person'], $options['user']);
    }

    public function testAPasskeyIsAddedWithItsNameAndThePersonIsTold(): void
    {
        $authenticator = new SoftwareAuthenticator();
        $passkey = $this->add($authenticator, '  My laptop ');

        self::assertSame([$passkey], $this->passkeys->of($this->me->id()));
        self::assertSame('My laptop', $passkey->name());
        self::assertSame($authenticator->credentialIdBase64Url(), $passkey->credentialId());
        self::assertEquals(new \DateTimeImmutable('2026-12-14 09:00:00'), $passkey->createdAt());
        self::assertEquals([[$this->me->id(), PasskeyChange::Added, 'My laptop', new \DateTimeImmutable('2026-12-14 09:00:00')]], $this->notices);
    }

    public function testTheAuthenticatorsThatHoldAPasskeyAreLeftOut(): void
    {
        $passkey = $this->add(new SoftwareAuthenticator());
        $options = $this->options($this->service()->begin($this->me->id())->options);

        self::assertSame([['type' => 'public-key', 'id' => $passkey->credentialId()]], $options['excludeCredentials']);
    }

    public function testTheSamePasskeyIsNotAddedTwice(): void
    {
        $authenticator = new SoftwareAuthenticator();
        $this->add($authenticator);

        $this->assertRefused(PasskeyRefused::ALREADY_ADDED, fn (): mixed => $this->add($authenticator));
        self::assertCount(1, $this->passkeys->passkeys);
        self::assertCount(1, $this->notices);
    }

    public function testANameIsNeeded(): void
    {
        $refused = $this->assertRefused(PasskeyRefused::NAME_BLANK, fn (): mixed => $this->add(new SoftwareAuthenticator(), '  '));

        self::assertSame(PasskeyRefused::NAME_FIELD, $refused->field());
        self::assertSame(RefusalKind::Invalid, $refused->kind());
        self::assertSame([], $this->passkeys->passkeys);
        self::assertSame([], $this->notices);
    }

    public function testATooLongNameIsRefused(): void
    {
        $this->assertRefused(PasskeyRefused::NAME_TOO_LONG, fn (): mixed => $this->add(new SoftwareAuthenticator(), str_repeat('x', Passkey::NAME_MAX_LENGTH + 1)));
    }

    public function testAPersonHasAtMostTenPasskeys(): void
    {
        for ($i = 0; $i < Passkey::MAX_PER_PERSON; ++$i) {
            $this->add(new SoftwareAuthenticator());
        }

        $this->assertRefused(PasskeyRefused::TOO_MANY, fn (): mixed => $this->service()->begin($this->me->id()));
    }

    public function testAnAnswerThatDoesNotVerifyAddsNothing(): void
    {
        $authenticator = new SoftwareAuthenticator();
        $authenticator->userVerified = false;

        $this->assertRefused(PasskeyRefused::NOT_VERIFIED, fn (): mixed => $this->add($authenticator));
        self::assertSame([], $this->passkeys->passkeys);
        self::assertSame([], $this->notices);
    }

    public function testAPasskeyIsRenamedWithoutANotice(): void
    {
        $passkey = $this->add(new SoftwareAuthenticator());
        $this->notices = [];

        self::assertSame('Phone', $this->service()->rename($this->me->id(), $passkey->id(), ' Phone ')->name());
        self::assertSame([], $this->notices);
    }

    public function testAPasskeyIsRemovedAndThePersonIsTold(): void
    {
        $passkey = $this->add(new SoftwareAuthenticator(), 'Laptop');
        $this->notices = [];
        $this->clock->sleep(60);

        $this->service()->remove($this->me->id(), $passkey->id());

        self::assertSame([], $this->passkeys->passkeys);
        self::assertEquals([[$this->me->id(), PasskeyChange::Removed, 'Laptop', new \DateTimeImmutable('2026-12-14 09:01:00')]], $this->notices);
    }

    public function testNobodyRenamesOrRemovesAnotherPersonsPasskey(): void
    {
        $passkey = $this->add(new SoftwareAuthenticator());

        $refused = $this->assertRefused(PasskeyRefused::NOT_FOUND, fn (): mixed => $this->service()->remove($this->colleague->id(), $passkey->id()));
        self::assertSame(RefusalKind::NotFound, $refused->kind());
        $this->assertRefused(PasskeyRefused::NOT_FOUND, fn (): mixed => $this->service()->rename($this->colleague->id(), $passkey->id(), 'Mine'));
        self::assertCount(1, $this->passkeys->passkeys);
        self::assertSame('Laptop', $passkey->name());
    }

    private function add(SoftwareAuthenticator $authenticator, string $name = 'Laptop'): Passkey
    {
        $challenge = $this->service()->begin($this->me->id());

        return $this->service()->add($this->me->id(), $challenge->state, $authenticator->create($challenge->options), $name);
    }

    private function service(): ManagePasskeys
    {
        $test = $this;
        $notice = new readonly class($test) implements PasskeyNotice {
            public function __construct(private ManagePasskeysTest $test)
            {
            }

            public function send(User $user, PasskeyChange $change, string $passkeyName, \DateTimeImmutable $at): void
            {
                $this->test->notices[] = [$user->id(), $change, $passkeyName, $at];
            }
        };

        return new ManagePasskeys($this->passkeys, $this->users, new WebAuthnPasskeyCeremony($this->clock, 'http://localhost', 'Foresi'), $notice, new WaysIn($this->users, $this->passkeys, $this->identities, $this->providers), $this->clock);
    }

    /**
     * @return array<mixed>
     */
    private function options(string $json): array
    {
        $options = json_decode($json, true, 16, \JSON_THROW_ON_ERROR);
        self::assertIsArray($options);

        return $options;
    }

    private function assertRefused(string $reason, \Closure $attempt): PasskeyRefused
    {
        try {
            $attempt();
        } catch (PasskeyRefused $refused) {
            self::assertSame($reason, $refused->reason(), $refused->getMessage());

            return $refused;
        }

        self::fail('The passkey was not refused.');
    }
}
