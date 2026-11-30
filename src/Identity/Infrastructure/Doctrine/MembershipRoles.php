<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Identity\Infrastructure\Doctrine;

use Doctrine\Bundle\DoctrineBundle\Attribute\AsDoctrineListener;
use Doctrine\ORM\Event\PostPersistEventArgs;
use Doctrine\ORM\Event\PostRemoveEventArgs;
use Doctrine\ORM\Event\PostUpdateEventArgs;
use Doctrine\ORM\Events;
use Foresi\Identity\Domain\Membership;
use Foresi\Identity\Domain\Role;
use Symfony\Contracts\Service\ResetInterface;

/**
 * The roles read in this request, by user id; null is a known absence. They are
 * dropped when a membership is saved and between requests (kernel.reset), so a
 * worker never carries one request's roles into the next.
 */
#[AsDoctrineListener(event: Events::postPersist)]
#[AsDoctrineListener(event: Events::postUpdate)]
#[AsDoctrineListener(event: Events::postRemove)]
final class MembershipRoles implements ResetInterface
{
    /** @var array<string, Role|null> */
    private array $roles = [];

    public function has(string $userId): bool
    {
        return \array_key_exists($userId, $this->roles);
    }

    public function get(string $userId): ?Role
    {
        return $this->roles[$userId] ?? null;
    }

    public function remember(string $userId, ?Role $role): void
    {
        $this->roles[$userId] = $role;
    }

    public function reset(): void
    {
        $this->roles = [];
    }

    public function postPersist(PostPersistEventArgs $args): void
    {
        $this->forget($args->getObject());
    }

    public function postUpdate(PostUpdateEventArgs $args): void
    {
        $this->forget($args->getObject());
    }

    public function postRemove(PostRemoveEventArgs $args): void
    {
        $this->forget($args->getObject());
    }

    private function forget(object $entity): void
    {
        if ($entity instanceof Membership) {
            $this->reset();
        }
    }
}
