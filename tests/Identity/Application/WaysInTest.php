<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Tests\Identity\Application;

use Foresi\Identity\Application\Passkey\PasskeyRefused;
use Foresi\Identity\Application\Provider\ProviderRefused;
use Foresi\Identity\Application\Provider\WaysIn;
use Foresi\Identity\Domain\ExternalIdentity;
use Foresi\Identity\Domain\Passkey;
use Foresi\Identity\Domain\SignInProvider;
use Foresi\Identity\Domain\SignInProviderKind;
use Foresi\Identity\Domain\User;
use Foresi\Shared\Contract\RefusalKind;
use Foresi\Tests\Identity\Support\InMemoryExternalIdentities;
use Foresi\Tests\Identity\Support\InMemoryPasskeys;
use Foresi\Tests\Identity\Support\InMemorySignInProviders;
use Foresi\Tests\Identity\Support\InMemoryUsers;
use PHPUnit\Framework\TestCase;

final class WaysInTest extends TestCase
{
    private InMemoryUsers $users;
    private InMemoryPasskeys $passkeys;
    private InMemoryExternalIdentities $identities;
    private InMemorySignInProviders $providers;
    private SignInProvider $google;
    private SignInProvider $okta;
    private User $person;

    protected function setUp(): void
    {
        $now = new \DateTimeImmutable('2026-12-16 09:00:00');
        $this->google = new SignInProvider('Google', SignInProviderKind::Google, 'https://accounts.google.com', 'https://accounts.google.com', 'client-1', 'sealed:secret', $now);
        $this->okta = new SignInProvider('Okta', SignInProviderKind::Oidc, 'https://id.example.com', 'https://id.example.com', 'client-2', 'sealed:secret', $now);
        $this->providers = new InMemorySignInProviders();
        $this->providers->save($this->google);
        $this->providers->save($this->okta);
        $this->person = new User('person@example.com', null, 'Example Person');
        $this->users = new InMemoryUsers($this->person);
        $this->passkeys = new InMemoryPasskeys();
        $this->identities = new InMemoryExternalIdentities();
    }

    public function testTheLastLinkedAccountOfSomeoneWithoutAPasswordStays(): void
    {
        $google = $this->linked($this->google);

        $refused = $this->unlinkRefused($this->person, $google);
        self::assertSame(ProviderRefused::LAST_WAY_IN, $refused->reason());
        self::assertSame(RefusalKind::Conflict, $refused->kind());

        $okta = $this->linked($this->okta);
        $this->waysIn()->denyUnlinkingLast($this->person, $google);

        $this->okta->change('Okta', 'client-2', false, false);
        self::assertSame(ProviderRefused::LAST_WAY_IN, $this->unlinkRefused($this->person, $google)->reason(), 'A provider that is off is no way in.');
        $this->waysIn()->denyUnlinkingLast($this->person, $okta);

        $this->passkey();
        $this->waysIn()->denyUnlinkingLast($this->person, $google);
    }

    public function testSomeoneWithAPasswordUnlinksAnyAccount(): void
    {
        $user = new User('password@example.com', 'hash', 'Has Password');

        $this->waysIn()->denyUnlinkingLast($user, $this->linked($this->google, $user));
        $this->addToAssertionCount(1);
    }

    public function testTheLastPasskeyOfSomeoneWithoutAPasswordStays(): void
    {
        $passkey = $this->passkey();

        $refused = $this->passkeyRefused($passkey);
        self::assertSame(PasskeyRefused::LAST_WAY_IN, $refused->reason());
        self::assertSame(RefusalKind::Conflict, $refused->kind());

        $this->passkey('Phone', 'b3RoZXI');
        $this->waysIn()->denyRemovingLast($this->person, $passkey);
        $this->passkeys->remove($this->passkeys->of($this->person->id())[1]);

        $this->linked($this->google);
        $this->waysIn()->denyRemovingLast($this->person, $passkey);
        $this->google->change('Google', 'client-1', false, false);
        self::assertSame(PasskeyRefused::LAST_WAY_IN, $this->passkeyRefused($passkey)->reason());

        $this->waysIn()->denyRemovingLast(new User('password@example.com', 'hash', 'Has Password'), $passkey);
    }

    public function testAPersonWithoutAPasswordConfirmsAtTheProvidersThatAreOn(): void
    {
        $this->linked($this->google);
        $this->linked($this->okta);
        $this->okta->change('Okta', 'client-2', false, false);

        self::assertSame([$this->google], $this->waysIn()->providersOf($this->person->id()));
        self::assertSame([], $this->waysIn()->providersOf('nobody'));
    }

    public function testThePeopleWhoSignInOnlyThroughAProviderAreNamedInOrder(): void
    {
        $this->linked($this->google);
        $zoe = new User('zoe@example.com', null, 'Zoe Example');
        $adam = new User('adam@example.com', null, 'Adam Example');
        $this->users->save($zoe);
        $this->users->save($adam);
        $this->linked($this->google, $zoe);
        $this->linked($this->google, $adam);
        $gone = new ExternalIdentity('gone', $this->google->id(), $this->google->issuer(), 'subject-gone', null, null, new \DateTimeImmutable('2026-12-16 09:00:00'));
        $this->identities->save($gone);

        self::assertSame([
            ['id' => $adam->id(), 'name' => 'Adam Example', 'email' => 'adam@example.com'],
            ['id' => $this->person->id(), 'name' => 'Example Person', 'email' => 'person@example.com'],
            ['id' => $zoe->id(), 'name' => 'Zoe Example', 'email' => 'zoe@example.com'],
        ], $this->waysIn()->onlyThrough($this->google));
        self::assertSame([], $this->waysIn()->onlyThrough($this->okta));
    }

    private function waysIn(): WaysIn
    {
        return new WaysIn($this->users, $this->passkeys, $this->identities, $this->providers);
    }

    private function linked(SignInProvider $provider, ?User $user = null): ExternalIdentity
    {
        $user ??= $this->person;
        $identity = new ExternalIdentity($user->id(), $provider->id(), $provider->issuer(), 'subject-'.$user->email(), null, null, new \DateTimeImmutable('2026-12-16 09:00:00'));
        $this->identities->save($identity);

        return $identity;
    }

    private function passkey(string $name = 'Laptop', string $credentialId = 'Y3JlZGVudGlhbA'): Passkey
    {
        $passkey = new Passkey($this->person->id(), $name, $credentialId, 'cHVibGlj', 0, ['internal'], '00000000-0000-0000-0000-000000000000', true, true, new \DateTimeImmutable('2026-12-16 09:00:00'));
        $this->passkeys->save($passkey);

        return $passkey;
    }

    private function unlinkRefused(User $user, ExternalIdentity $identity): ProviderRefused
    {
        try {
            $this->waysIn()->denyUnlinkingLast($user, $identity);
        } catch (ProviderRefused $refused) {
            return $refused;
        }
        self::fail('Nothing was refused.');
    }

    private function passkeyRefused(Passkey $passkey): PasskeyRefused
    {
        try {
            $this->waysIn()->denyRemovingLast($this->person, $passkey);
        } catch (PasskeyRefused $refused) {
            return $refused;
        }
        self::fail('Nothing was refused.');
    }
}
