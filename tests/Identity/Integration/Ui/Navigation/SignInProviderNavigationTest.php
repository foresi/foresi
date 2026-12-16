<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Tests\Identity\Integration\Ui\Navigation;

use Foresi\Identity\Contract\StaffCheck;
use Foresi\Identity\Domain\Role;
use Foresi\Identity\Domain\User;
use Foresi\Identity\Infrastructure\Security\SecurityUser;
use Foresi\Identity\Integration\Ui\Navigation\SignInProviderNavigation;
use Foresi\Tests\Identity\Support\ProviderTestKit;
use Foresi\Ui\Contract\Navigation\CoreNavigationAreas;
use Foresi\Ui\Contract\Navigation\NavigationArea;
use Foresi\Ui\Contract\Navigation\NavigationItem;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorage;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;

/**
 * Settings > Sign-in providers is for an owner of the staff; Profile > Linked accounts is for every
 * signed-in person.
 */
final class SignInProviderNavigationTest extends TestCase
{
    private User $person;

    protected function setUp(): void
    {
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

    public function testEverySignedInPersonHasLinkedAccounts(): void
    {
        $items = $this->items(Role::Member, staff: true);

        self::assertCount(1, $items);
        self::assertSame([NavigationArea::PROFILE, 'nav.item.linked_accounts', 'link-2', 'app_account_linked_accounts', 13, ['app_account_linked_accounts'], CoreNavigationAreas::SECTION_SECURITY], $this->describe($items[0]));
        self::assertSame([], $this->items(Role::Member, staff: true, signedIn: false));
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

        return iterator_to_array(new SignInProviderNavigation(ProviderTestKit::ownerCheck($role), $staffCheck, new Security($container))->items(), false);
    }

    /**
     * @return array{string, string, string, string, int, list<string>, ?string}
     */
    private function describe(NavigationItem $item): array
    {
        return [$item->area, $item->labelKey, $item->icon, $item->route, $item->weight, $item->routePrefixes, $item->section];
    }
}
