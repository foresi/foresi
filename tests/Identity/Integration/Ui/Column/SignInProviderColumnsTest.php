<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Tests\Identity\Integration\Ui\Column;

use Foresi\Identity\Application\Provider\ManageExternalIdentities;
use Foresi\Identity\Application\Provider\WaysIn;
use Foresi\Identity\Application\View\SignInProviderLists;
use Foresi\Identity\Domain\ExternalIdentity;
use Foresi\Identity\Domain\SignInProvider;
use Foresi\Identity\Domain\SignInProviderKind;
use Foresi\Identity\Integration\Ui\Column\SignInProviderColumns;
use Foresi\Instance\Application\ConfiguredZone;
use Foresi\Instance\Application\InstanceClock;
use Foresi\Instance\Application\ZoneFallback;
use Foresi\Tests\Identity\Support\InMemoryExternalIdentities;
use Foresi\Tests\Identity\Support\InMemoryPasskeys;
use Foresi\Tests\Identity\Support\InMemorySignInProviders;
use Foresi\Tests\Identity\Support\InMemoryUsers;
use Foresi\Tests\Identity\Support\ProviderTestKit;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;

/**
 * The columns of Settings > Sign-in providers and of Profile > Linked accounts.
 */
final class SignInProviderColumnsTest extends TestCase
{
    private InMemorySignInProviders $providers;
    private SignInProvider $google;

    protected function setUp(): void
    {
        $this->providers = new InMemorySignInProviders();
        $this->google = new SignInProvider('Google', SignInProviderKind::Google, 'https://accounts.google.com', 'https://accounts.google.com', 'client-1', 'sealed', new \DateTimeImmutable('2026-12-15 09:00:00 UTC'));
        $this->providers->save($this->google);
    }

    public function testAnotherListHasNoColumns(): void
    {
        self::assertSame([], $this->columns()->attributes('identity.people'));
    }

    public function testTheProvidersShowTheirNameKindIssuerAndWhetherTheyAreOn(): void
    {
        self::assertSame([
            ['name', 'providers.column.name', 'text', true, 10, true, true, true, []],
            ['kind', 'providers.column.kind', 'text', true, 20, false, false, false, []],
            ['issuer', 'providers.column.issuer', 'text', true, 30, false, false, true, []],
            ['enabled', 'providers.column.enabled', 'text', false, 40, false, true, false, []],
        ], ColumnTestSupport::describe($this->columns()->attributes(SignInProviderLists::KEY)));
    }

    public function testAProviderRowShowsItsValues(): void
    {
        $attributes = [...$this->columns()->attributes(SignInProviderLists::KEY)];

        self::assertSame('Google', ColumnTestSupport::find($attributes, 'name')->value($this->google));
        self::assertSame('Google', ColumnTestSupport::find($attributes, 'name')->cell($this->google));
        self::assertSame('providers.kind.google', ColumnTestSupport::find($attributes, 'kind')->value($this->google));
        self::assertSame('providers.kind.google', ColumnTestSupport::find($attributes, 'kind')->cell($this->google));
        self::assertSame('https://accounts.google.com', ColumnTestSupport::find($attributes, 'issuer')->value($this->google));
        self::assertSame('https://accounts.google.com', ColumnTestSupport::find($attributes, 'issuer')->cell($this->google));
        self::assertSame('providers.state.on', ColumnTestSupport::find($attributes, 'enabled')->value($this->google));
        self::assertSame('providers.state.on', ColumnTestSupport::find($attributes, 'enabled')->cell($this->google));
    }

    public function testAProviderThatIsOffIsFlagged(): void
    {
        $this->google->change('Google', 'client-1', false, false);
        $attributes = [...$this->columns()->attributes(SignInProviderLists::KEY)];

        self::assertSame('Google', ColumnTestSupport::find($attributes, 'name')->value($this->google));
        self::assertSame(['text' => 'Google', 'flag' => ['label' => 'providers.state.off', 'tone' => 'gray']], ColumnTestSupport::find($attributes, 'name')->cell($this->google));
        self::assertSame('providers.state.off', ColumnTestSupport::find($attributes, 'enabled')->value($this->google));
    }

    public function testTheLinkedAccountsShowTheProviderAccountAndDates(): void
    {
        self::assertSame([
            ['provider', 'linked_accounts.column.provider', 'text', true, 10, true, true, true, []],
            ['account', 'linked_accounts.column.account', 'text', true, 20, false, true, true, []],
            ['linked', 'linked_accounts.column.linked', 'text', true, 30, false, false, false, []],
            ['last_used', 'linked_accounts.column.last_used', 'text', true, 40, false, true, false, ['lastUsed']],
        ], ColumnTestSupport::describe($this->columns()->attributes(SignInProviderLists::LINKED_KEY)));
    }

    public function testALinkedAccountRowShowsItsValuesInTheInstancesZone(): void
    {
        $attributes = [...$this->columns()->attributes(SignInProviderLists::LINKED_KEY)];
        $identity = new ExternalIdentity('user-1', $this->google->id(), $this->google->issuer(), 'subject-1', null, 'person@gmail.example.com', new \DateTimeImmutable('2026-12-15 09:00:00 UTC'));

        self::assertSame('Google', ColumnTestSupport::find($attributes, 'provider')->value($identity));
        self::assertSame('Google', ColumnTestSupport::find($attributes, 'provider')->cell($identity));
        self::assertSame('person@gmail.example.com', ColumnTestSupport::find($attributes, 'account')->value($identity));
        self::assertSame('person@gmail.example.com', ColumnTestSupport::find($attributes, 'account')->cell($identity));
        self::assertSame('2026-12-15 10:00', ColumnTestSupport::find($attributes, 'linked')->value($identity));
        self::assertSame('2026-12-15 10:00', ColumnTestSupport::find($attributes, 'linked')->cell($identity));
        self::assertSame('linked_accounts.never', ColumnTestSupport::find($attributes, 'last_used')->value($identity));
        self::assertSame('linked_accounts.never', ColumnTestSupport::find($attributes, 'last_used')->cell($identity));

        $identity->used(new \DateTimeImmutable('2026-12-16 08:30:00 UTC'));
        self::assertSame('2026-12-16 09:30', ColumnTestSupport::find($attributes, 'last_used')->value($identity));
        self::assertSame('2026-12-16 09:30', ColumnTestSupport::find($attributes, 'last_used')->cell($identity));
    }

    public function testAnAccountWithoutAnEmailOrProviderSaysSo(): void
    {
        $attributes = [...$this->columns()->attributes(SignInProviderLists::LINKED_KEY)];
        $identity = new ExternalIdentity('user-1', 'gone', 'https://id.example.com', 'subject-1', null, null, new \DateTimeImmutable('2026-12-15 09:00:00 UTC'));

        self::assertSame('linked_accounts.no_email', ColumnTestSupport::find($attributes, 'account')->value($identity));
        self::assertSame('https://id.example.com', ColumnTestSupport::find($attributes, 'provider')->value($identity));
    }

    private function columns(): SignInProviderColumns
    {
        $zone = new class implements ZoneFallback {
            public function zone(): ?\DateTimeZone
            {
                return null;
            }
        };
        $links = new InMemoryExternalIdentities();
        $users = new InMemoryUsers();
        $identities = new ManageExternalIdentities($links, $this->providers, $users, new ProviderTestKit(), new WaysIn($users, new InMemoryPasskeys(), $links, $this->providers), new MockClock('2026-12-15 09:00:00'));

        return new SignInProviderColumns(new InstanceClock(new ConfiguredZone('Europe/Prague'), $zone, new MockClock('2026-12-15 09:00:00', 'UTC')), ColumnTestSupport::translator(), $identities);
    }
}
