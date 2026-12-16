<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Tests\Identity\Application;

use Foresi\Identity\Application\Provider\ManageSignInProviders;
use Foresi\Identity\Application\Provider\ProviderRefused;
use Foresi\Identity\Application\Provider\SignInProviderInput;
use Foresi\Identity\Application\Provider\WaysIn;
use Foresi\Identity\Domain\ExternalIdentity;
use Foresi\Identity\Domain\Passkey;
use Foresi\Identity\Domain\Role;
use Foresi\Identity\Domain\SignInProvider;
use Foresi\Identity\Domain\SignInProviderKind;
use Foresi\Identity\Domain\User;
use Foresi\Shared\Contract\RefusalKind;
use Foresi\Tests\Identity\Support\FakeOpenIdProvider;
use Foresi\Tests\Identity\Support\InMemoryExternalIdentities;
use Foresi\Tests\Identity\Support\InMemoryPasskeys;
use Foresi\Tests\Identity\Support\InMemorySignInProviders;
use Foresi\Tests\Identity\Support\InMemoryUsers;
use Foresi\Tests\Identity\Support\PlainSealer;
use Foresi\Tests\Identity\Support\ProviderTestKit;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;

/**
 * An owner sets up the providers people sign in with (ADR 0060): each is
 * checked by reading its configuration, keeps the issuer that configuration
 * names, and seals its secret.
 */
final class ManageSignInProvidersTest extends TestCase
{
    private InMemorySignInProviders $providers;
    private InMemoryExternalIdentities $identities;
    private InMemoryUsers $users;
    private InMemoryPasskeys $passkeys;
    private FakeOpenIdProvider $openId;
    private PlainSealer $sealer;
    private Role $role = Role::Owner;

    protected function setUp(): void
    {
        $this->providers = new InMemorySignInProviders();
        $this->identities = new InMemoryExternalIdentities();
        $this->users = new InMemoryUsers();
        $this->passkeys = new InMemoryPasskeys();
        $this->openId = new FakeOpenIdProvider();
        $this->openId->issuers = [
            'https://accounts.google.com' => 'https://accounts.google.com',
            'https://login.microsoftonline.com/example.onmicrosoft.com/v2.0' => 'https://login.microsoftonline.com/9188040d-6c67-4c5b-b112-36a304b66dad/v2.0',
            'https://id.example.com' => 'https://id.example.com/',
        ];
        $this->sealer = new PlainSealer();
    }

    public function testAnOwnerAddsGoogle(): void
    {
        $provider = $this->service()->add(new SignInProviderInput(SignInProviderKind::Google, ' Google ', '', ' client-1 ', ' secret-1 '));

        self::assertSame('Google', $provider->name());
        self::assertSame('https://accounts.google.com', $provider->discoveryUrl());
        self::assertSame('https://accounts.google.com', $provider->issuer());
        self::assertSame('client-1', $provider->clientId());
        self::assertSame('sealed:secret-1', $provider->clientSecretSealed());
        self::assertTrue($provider->isEnabled());
        self::assertEquals(new \DateTimeImmutable('2026-12-15 09:00:00'), $provider->createdAt());
        self::assertSame([$provider], $this->service()->all());
    }

    public function testMicrosoftKeepsTheIssuerItsDirectoryNames(): void
    {
        $provider = $this->service()->add(new SignInProviderInput(SignInProviderKind::Microsoft, 'Microsoft', 'example.onmicrosoft.com', 'client-1', 'secret-1', enabled: false));

        self::assertSame('https://login.microsoftonline.com/9188040d-6c67-4c5b-b112-36a304b66dad/v2.0', $provider->issuer());
        self::assertFalse($provider->isEnabled());
        self::assertSame([], $this->service()->enabled());
    }

    public function testAnyProviderIsNamedByItsIssuer(): void
    {
        $provider = $this->service()->add(new SignInProviderInput(SignInProviderKind::Oidc, 'Okta', 'https://id.example.com/', 'client-1', 'secret-1'));

        self::assertSame('https://id.example.com', $provider->issuer());
        self::assertSame([$provider], $this->service()->enabled());
    }

    public function testOnlyAnOwnerSetsUpProviders(): void
    {
        $this->role = Role::Member;

        $refused = $this->refused(fn (): SignInProvider => $this->service()->add($this->google()));
        self::assertSame(RefusalKind::Forbidden, $refused->kind());
        self::assertSame(ProviderRefused::NOT_OWNER, $this->refused(fn (): array => $this->service()->all())->reason());
        self::assertSame(ProviderRefused::NOT_OWNER, $this->refused(fn (): SignInProvider => $this->service()->get('provider-1'))->reason());
        self::assertSame([], $this->providers->all());
    }

    public function testEachFieldIsChecked(): void
    {
        $cases = [
            [ProviderRefused::NAME, new SignInProviderInput(SignInProviderKind::Google, ' ', '', 'client-1', 'secret-1')],
            [ProviderRefused::ISSUER, new SignInProviderInput(SignInProviderKind::Oidc, 'Okta', 'http://id.example.com', 'client-1', 'secret-1')],
            [ProviderRefused::ISSUER, new SignInProviderInput(SignInProviderKind::Microsoft, 'Microsoft', 'common', 'client-1', 'secret-1')],
            [ProviderRefused::CLIENT_ID, new SignInProviderInput(SignInProviderKind::Google, 'Google', '', '  ', 'secret-1')],
            [ProviderRefused::CLIENT_ID, new SignInProviderInput(SignInProviderKind::Google, 'Google', '', str_repeat('a', 256), 'secret-1')],
            [ProviderRefused::SECRET, new SignInProviderInput(SignInProviderKind::Google, 'Google', '', 'client-1', ' ')],
            [ProviderRefused::UNREACHABLE, new SignInProviderInput(SignInProviderKind::Oidc, 'Okta', 'https://nowhere.example.com', 'client-1', 'secret-1')],
        ];
        foreach ($cases as [$reason, $input]) {
            $refused = $this->refused(fn (): SignInProvider => $this->service()->add($input));
            self::assertSame($reason, $refused->reason());
            self::assertSame(RefusalKind::Invalid, $refused->kind());
        }
        self::assertSame(ProviderRefused::ISSUER_FIELD, $this->refused(fn (): SignInProvider => $this->service()->add($cases[1][1]))->field());
        self::assertSame([], $this->providers->all());
        self::assertSame(str_repeat('a', 255), $this->service()->add(new SignInProviderInput(SignInProviderKind::Google, 'Google', '', str_repeat('a', 255), 'secret-1'))->clientId());
    }

    public function testAConfigurationMustNameAnIssuerOnItsOwnAddress(): void
    {
        foreach (['https://other.example.com', 'http://id.example.com', 'https://login.microsoftonline.com/{tenantid}/v2.0'] as $issuer) {
            $this->openId->issuers['https://id.example.com'] = $issuer;
            $this->openId->issuers['https://login.microsoftonline.com/example.onmicrosoft.com/v2.0'] = $issuer;

            self::assertSame(ProviderRefused::UNREACHABLE, $this->refused(fn (): SignInProvider => $this->service()->add(new SignInProviderInput(SignInProviderKind::Oidc, 'Okta', 'https://id.example.com', 'client-1', 'secret-1')))->reason());
        }
        $this->openId->issuers['https://login.microsoftonline.com/example.onmicrosoft.com/v2.0'] = 'https://login.microsoftonline.com/{tenantid}/v2.0';
        self::assertSame(ProviderRefused::UNREACHABLE, $this->refused(fn (): SignInProvider => $this->service()->add(new SignInProviderInput(SignInProviderKind::Microsoft, 'Microsoft', 'example.onmicrosoft.com', 'client-1', 'secret-1')))->reason());
        $this->openId->issuers['https://ID.example.com'] = 'https://id.example.com/realm';
        self::assertSame('https://id.example.com/realm', $this->service()->add(new SignInProviderInput(SignInProviderKind::Oidc, 'Keycloak', 'https://ID.example.com', 'client-1', 'secret-1'))->issuer(), 'A host is the same in any case.');
        $this->openId->issuers['https://id.example.com'] = 'https://ID.example.com/realm';
        self::assertSame('https://ID.example.com/realm', $this->service()->add(new SignInProviderInput(SignInProviderKind::Oidc, 'Okta', 'https://id.example.com', 'client-1', 'secret-1'))->issuer());
    }

    public function testAnIssuerIsSetUpOnce(): void
    {
        $this->service()->add($this->google());

        $refused = $this->refused(fn (): SignInProvider => $this->service()->add($this->google()));
        self::assertSame(ProviderRefused::ISSUER_TAKEN, $refused->reason());
        self::assertSame('A sign-in provider with this issuer is set up already.', $refused->getMessage());
    }

    public function testAnInstanceHasAtMostTenProviders(): void
    {
        for ($i = 0; $i < SignInProvider::MAX; ++$i) {
            $this->openId->issuers['https://id'.$i.'.example.com'] = 'https://id'.$i.'.example.com';
            $this->service()->add(new SignInProviderInput(SignInProviderKind::Oidc, 'Provider '.$i, 'https://id'.$i.'.example.com', 'client-1', 'secret-1'));
        }

        self::assertSame(ProviderRefused::TOO_MANY, $this->refused(fn (): SignInProvider => $this->service()->add($this->google()))->reason());
    }

    public function testWithoutAKeyNoSecretIsKept(): void
    {
        $this->sealer->configured = false;

        self::assertSame(ProviderRefused::SEALING_UNAVAILABLE, $this->refused(fn (): SignInProvider => $this->service()->add($this->google()))->reason());
    }

    public function testTheOwnerChoosesWhetherTheProvidersMultiFactorSignInIsTrusted(): void
    {
        $provider = $this->service()->add($this->google());
        self::assertFalse($provider->trustsProviderMfa());
        self::assertTrue($provider->isEnabled());

        $trusted = $this->service()->add(new SignInProviderInput(SignInProviderKind::Microsoft, 'Microsoft', 'example.onmicrosoft.com', 'client-1', 'secret-1', trustsProviderMfa: true));
        self::assertTrue($trusted->trustsProviderMfa());
        self::assertTrue($trusted->isEnabled());

        $this->service()->change($provider->id(), new SignInProviderInput(SignInProviderKind::Google, 'Google', '', 'client-1', '', trustsProviderMfa: true));
        self::assertTrue($provider->trustsProviderMfa());
        $this->service()->change($provider->id(), new SignInProviderInput(SignInProviderKind::Google, 'Google', '', 'client-1', ''));
        self::assertFalse($provider->trustsProviderMfa());
    }

    public function testAChangeKeepsTheSecretUnlessANewOneIsGiven(): void
    {
        $provider = $this->service()->add($this->google());

        $this->service()->change($provider->id(), new SignInProviderInput(SignInProviderKind::Google, 'Work Google', 'ignored', 'client-2', ' ', enabled: false));
        self::assertSame('Work Google', $provider->name());
        self::assertSame('client-2', $provider->clientId());
        self::assertFalse($provider->isEnabled());
        self::assertSame('sealed:secret-1', $provider->clientSecretSealed());
        self::assertSame('https://accounts.google.com', $provider->issuer());

        $this->service()->change($provider->id(), new SignInProviderInput(SignInProviderKind::Google, 'Work Google', '', 'client-2', 'secret-2'));
        self::assertSame('sealed:secret-2', $provider->clientSecretSealed());
        self::assertTrue($provider->isEnabled());

        self::assertSame(ProviderRefused::NAME, $this->refused(fn (): SignInProvider => $this->service()->change($provider->id(), new SignInProviderInput(SignInProviderKind::Google, '', '', 'client-2', '')))->reason());
        self::assertSame(ProviderRefused::CLIENT_ID, $this->refused(fn (): SignInProvider => $this->service()->change($provider->id(), new SignInProviderInput(SignInProviderKind::Google, 'Google', '', '', '')))->reason());
        self::assertSame(ProviderRefused::NOT_FOUND, $this->refused(fn (): SignInProvider => $this->service()->change('nothing', $this->google()))->reason());
        self::assertSame(RefusalKind::NotFound, $this->refused(fn (): SignInProvider => $this->service()->get('nothing'))->kind());
    }

    public function testRemovingAProviderUnlinksTheAccountsLinkedThroughIt(): void
    {
        $google = $this->service()->add($this->google());
        $okta = $this->service()->add(new SignInProviderInput(SignInProviderKind::Oidc, 'Okta', 'https://id.example.com', 'client-1', 'secret-1'));
        $now = new \DateTimeImmutable('2026-12-15 09:00:00');
        $this->identities->save(new ExternalIdentity('user-1', $google->id(), $google->issuer(), 'subject-1', null, null, $now));
        $this->identities->save(new ExternalIdentity('user-1', $okta->id(), $okta->issuer(), 'subject-1', null, null, $now));

        self::assertSame($google, $this->service()->remove($google->id()));

        self::assertSame([$okta], $this->providers->all());
        self::assertSame(1, $this->identities->count());
        self::assertSame($okta->id(), $this->identities->of('user-1')[0]->providerId());
    }

    public function testAProviderThatIsSomeonesOnlyWayInIsNotRemovedButTurnsOff(): void
    {
        $google = $this->service()->add($this->google());
        $okta = $this->service()->add(new SignInProviderInput(SignInProviderKind::Oidc, 'Okta', 'https://id.example.com', 'client-1', 'secret-1'));
        $only = new User('only@example.com', null, 'Only Google');
        $withPassword = new User('password@example.com', 'hash', 'Has Password');
        $alsoOkta = new User('okta@example.com', null, 'Also Okta');
        $withPasskey = new User('passkey@example.com', null, 'Has Passkey');
        foreach ([$only, $withPassword, $alsoOkta, $withPasskey] as $user) {
            $this->users->save($user);
            $this->linked($user, $google);
        }
        $this->linked($alsoOkta, $okta);
        $this->passkeys->save(new Passkey($withPasskey->id(), 'Laptop', 'Y3JlZGVudGlhbA', 'cHVibGlj', 0, ['internal'], '00000000-0000-0000-0000-000000000000', true, true, new \DateTimeImmutable('2026-12-15 09:00:00')));
        $person = ['id' => $only->id(), 'name' => 'Only Google', 'email' => 'only@example.com'];

        self::assertSame([$person], $this->service()->onlyThrough($google->id()));
        $refused = $this->refused(fn (): SignInProvider => $this->service()->remove($google->id()));
        self::assertSame(ProviderRefused::ONLY_WAY_IN, $refused->reason());
        self::assertSame(RefusalKind::Conflict, $refused->kind());
        self::assertSame(['affected_people_ids' => [$only->id()]], $refused->details());
        self::assertCount(2, $this->providers->all());
        self::assertSame(5, $this->identities->count());

        self::assertSame([$person], $this->service()->turn($google->id(), false), 'Turning it off is allowed and says whom it leaves.');
        self::assertFalse($google->isEnabled());
        self::assertSame('Google', $google->name());
        self::assertSame('client-1', $google->clientId());
        self::assertSame(5, $this->identities->count(), 'The links stay.');

        $this->service()->turn($okta->id(), false);
        $both = $this->service()->onlyThrough($google->id());
        self::assertSame(['Also Okta', 'Only Google'], array_column($both, 'name'), 'A provider that is off is no way in.');

        self::assertSame($both, $this->service()->turn($google->id(), true));
        self::assertTrue($google->isEnabled());
    }

    public function testOnlyAnOwnerTurnsAProviderOnOrOff(): void
    {
        $google = $this->service()->add($this->google());
        $this->role = Role::Member;

        self::assertSame(ProviderRefused::NOT_OWNER, $this->refused(fn (): array => $this->service()->turn($google->id(), false))->reason());
        self::assertSame(ProviderRefused::NOT_OWNER, $this->refused(fn (): array => $this->service()->onlyThrough($google->id()))->reason());
        self::assertTrue($google->isEnabled());
    }

    private function linked(User $user, SignInProvider $provider): void
    {
        $this->identities->save(new ExternalIdentity($user->id(), $provider->id(), $provider->issuer(), 'subject-'.$user->email(), null, null, new \DateTimeImmutable('2026-12-15 09:00:00')));
    }

    private function google(): SignInProviderInput
    {
        return new SignInProviderInput(SignInProviderKind::Google, 'Google', '', 'client-1', 'secret-1');
    }

    private function service(): ManageSignInProviders
    {
        return new ManageSignInProviders($this->providers, $this->identities, $this->openId, $this->sealer, ProviderTestKit::ownerCheck($this->role), new WaysIn($this->users, $this->passkeys, $this->identities, $this->providers), new MockClock('2026-12-15 09:00:00'));
    }

    private function refused(\Closure $attempt): ProviderRefused
    {
        try {
            $attempt();
        } catch (ProviderRefused $refused) {
            return $refused;
        }
        self::fail('Nothing was refused.');
    }
}
