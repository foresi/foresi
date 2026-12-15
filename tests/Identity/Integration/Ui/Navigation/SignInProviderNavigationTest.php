<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Tests\Identity\Integration\Ui\Navigation;

use Foresi\Identity\Application\Provider\ManageSignInProviders;
use Foresi\Identity\Contract\StaffCheck;
use Foresi\Identity\Domain\ExternalIdentity;
use Foresi\Identity\Domain\Role;
use Foresi\Identity\Domain\SignInProvider;
use Foresi\Identity\Domain\SignInProviderKind;
use Foresi\Identity\Domain\User;
use Foresi\Identity\Infrastructure\Security\SecurityUser;
use Foresi\Identity\Integration\Ui\Navigation\SignInProviderNavigation;
use Foresi\Tests\Identity\Support\FakeOpenIdProvider;
use Foresi\Tests\Identity\Support\InMemoryExternalIdentities;
use Foresi\Tests\Identity\Support\InMemorySignInProviders;
use Foresi\Tests\Identity\Support\PlainSealer;
use Foresi\Tests\Identity\Support\ProviderTestKit;
use Foresi\Ui\Contract\Navigation\CoreNavigationAreas;
use Foresi\Ui\Contract\Navigation\NavigationArea;
use Foresi\Ui\Contract\Navigation\NavigationItem;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorage;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;

/**
 * Settings > Sign-in providers is for an owner of the staff; Profile > Linked accounts appears once
 * the instance offers a provider or the person has an account linked.
 */
final class SignInProviderNavigationTest extends TestCase
{
    private InMemorySignInProviders $providers;
    private InMemoryExternalIdentities $identities;
    private User $person;

    protected function setUp(): void
    {
        $this->providers = new InMemorySignInProviders();
        $this->identities = new InMemoryExternalIdentities();
        $this->person = new User('person@example.com', 'hash', 'Example Person');
    }

    public function testAnOwnerOfTheStaffSetsUpProviders(): void
    {
        $items = $this->items(Role::Owner, staff: true, signedIn: false);

        self::assertCount(1, $items);
        self::assertSame([NavigationArea::SETTINGS, 'nav.item.sign_in_providers', 'log-in', 'app_sign_in_providers', 14, ['app_sign_in_providers'], CoreNavigationAreas::SECTION_FIRM], $this->describe($items[0]));
    }

    public function testNobodyElseSeesTheProviders(): void
    {
        self::assertSame([], $this->items(Role::Member, staff: true, signedIn: false));
        self::assertSame([], $this->items(Role::Owner, staff: false, signedIn: false));
        self::assertSame([], $this->items(Role::Member, staff: false, signedIn: false));
    }

    public function testLinkedAccountsAppearWhenAProviderIsOn(): void
    {
        self::assertSame([], $this->items(Role::Member, staff: true));

        $provider = new SignInProvider('Google', SignInProviderKind::Google, 'https://accounts.google.com', 'https://accounts.google.com', 'client-1', 'sealed', new \DateTimeImmutable());
        $this->providers->save($provider);
        $items = $this->items(Role::Member, staff: true);

        self::assertCount(1, $items);
        self::assertSame([NavigationArea::PROFILE, 'nav.item.linked_accounts', 'link-2', 'app_account_linked_accounts', 13, ['app_account_linked_accounts'], CoreNavigationAreas::SECTION_SECURITY], $this->describe($items[0]));
        self::assertSame([], $this->items(Role::Member, staff: true, signedIn: false));

        $provider->change('Google', 'client-1', false);
        self::assertSame([], $this->items(Role::Member, staff: true));
    }

    public function testLinkedAccountsStayWhileThePersonHasOne(): void
    {
        $this->identities->save(new ExternalIdentity($this->person->id(), 'provider-1', 'https://id.example.com', 'subject-1', null, null, new \DateTimeImmutable()));
        $this->identities->save(new ExternalIdentity('other', 'provider-1', 'https://id.example.com', 'subject-2', null, null, new \DateTimeImmutable()));

        self::assertCount(1, $this->items(Role::Member, staff: true));

        $this->identities->removeOfProvider('provider-1');
        $this->identities->save(new ExternalIdentity('other', 'provider-1', 'https://id.example.com', 'subject-2', null, null, new \DateTimeImmutable()));
        self::assertSame([], $this->items(Role::Member, staff: true));
    }

    /**
     * @return list<NavigationItem>
     *
     * @phpstan-impure
     */
    private function items(Role $role, bool $staff, bool $signedIn = true): array
    {
        $staffCheck = new readonly class($staff) implements StaffCheck {
            public function __construct(private bool $staff)
            {
            }

            public function isStaff(): bool
            {
                return $this->staff;
            }

            public function isStaffMember(string $userId): bool
            {
                return $this->staff;
            }
        };
        $tokens = new TokenStorage();
        if ($signedIn) {
            $tokens->setToken(new UsernamePasswordToken(SecurityUser::fromUser($this->person), 'main'));
        }
        $container = new readonly class($tokens) implements ContainerInterface {
            public function __construct(private TokenStorage $tokens)
            {
            }

            public function get(string $id): TokenStorage
            {
                return $this->tokens;
            }

            public function has(string $id): bool
            {
                return 'security.token_storage' === $id;
            }
        };
        $manage = new ManageSignInProviders($this->providers, $this->identities, new FakeOpenIdProvider(), new PlainSealer(), ProviderTestKit::ownerCheck($role), new MockClock());

        return iterator_to_array(new SignInProviderNavigation(ProviderTestKit::ownerCheck($role), $staffCheck, $manage, $this->identities, new Security($container))->items(), false);
    }

    /**
     * @return array{string, string, string, string, int, list<string>, ?string}
     */
    private function describe(NavigationItem $item): array
    {
        return [$item->area, $item->labelKey, $item->icon, $item->route, $item->weight, $item->routePrefixes, $item->section];
    }
}
