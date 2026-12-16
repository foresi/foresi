<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Tests\Identity\Support;

use Foresi\Audit\Application\AuditActor;
use Foresi\Audit\Domain\ActorKind;
use Foresi\Identity\Application\MembershipDirectory;
use Foresi\Identity\Application\Organisation;
use Foresi\Identity\Application\OwnerCheck;
use Foresi\Identity\Application\Provider\ExternalIdentityChange;
use Foresi\Identity\Application\Provider\ExternalIdentityNotice;
use Foresi\Identity\Domain\Role;
use Foresi\Identity\Domain\User;

/**
 * The pieces the sign-in provider services need, in memory: an owner check with a chosen role, and
 * the notices the person would get.
 */
final class ProviderTestKit implements ExternalIdentityNotice
{
    /** @var list<array{user: string, change: ExternalIdentityChange, provider: string, account: ?string, at: \DateTimeImmutable}> */
    public array $notices = [];

    public function send(User $user, ExternalIdentityChange $change, string $providerName, ?string $account, \DateTimeImmutable $at): void
    {
        $this->notices[] = ['user' => $user->email(), 'change' => $change, 'provider' => $providerName, 'account' => $account, 'at' => $at];
    }

    public static function ownerCheck(?Role $role): OwnerCheck
    {
        $memberships = new readonly class($role) implements MembershipDirectory {
            public function __construct(private ?Role $role)
            {
            }

            public function roleOf(string $userId): ?Role
            {
                return $this->role;
            }

            public function organisationOf(string $userId): ?Organisation
            {
                return null;
            }
        };
        $actor = new class implements AuditActor {
            public function userId(): string
            {
                return 'user-1';
            }

            public function kind(): ActorKind
            {
                return ActorKind::User;
            }
        };

        return new OwnerCheck($memberships, $actor);
    }
}
