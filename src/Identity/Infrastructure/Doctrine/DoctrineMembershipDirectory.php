<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Identity\Infrastructure\Doctrine;

use Doctrine\Bundle\DoctrineBundle\Attribute\AsDoctrineListener;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Event\PostPersistEventArgs;
use Doctrine\ORM\Event\PostRemoveEventArgs;
use Doctrine\ORM\Event\PostUpdateEventArgs;
use Doctrine\ORM\Events;
use Foresi\Identity\Application\MembershipDirectory;
use Foresi\Identity\Application\Organisation;
use Foresi\Identity\Domain\Membership;
use Foresi\Identity\Domain\Role;
use Foresi\Party\Application\InstanceFirm;
use Symfony\Contracts\Service\ResetInterface;

/**
 * The organisation is named after the firm of the instance (ADR 0039); before
 * the first-run setup, after the product.
 *
 * A role is read once per user and request: a page checks it many times. The
 * answers are dropped when a membership is saved and between requests, so a
 * worker never carries one request's roles into the next.
 */
#[AsDoctrineListener(event: Events::postPersist)]
#[AsDoctrineListener(event: Events::postUpdate)]
#[AsDoctrineListener(event: Events::postRemove)]
final class DoctrineMembershipDirectory implements MembershipDirectory, ResetInterface
{
    private const string PRODUCT_NAME = 'Foresi';

    /** @var array<string, Role|null> by user id; null is a known absence */
    private array $roles = [];

    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly InstanceFirm $firm,
    ) {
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

    /**
     * Deactivated memberships are left out: they no longer let the person in.
     */
    public function roleOf(string $userId): ?Role
    {
        if (!\array_key_exists($userId, $this->roles)) {
            $this->roles[$userId] = $this->read($userId);
        }

        return $this->roles[$userId];
    }

    private function forget(object $entity): void
    {
        if ($entity instanceof Membership) {
            $this->roles = [];
        }
    }

    private function read(string $userId): ?Role
    {
        /** @var list<Role|string> $roles */
        $roles = $this->entityManager
            ->createQuery('SELECT m.role FROM '.Membership::class.' m WHERE IDENTITY(m.user) = :user AND m.disabledAt IS NULL')
            ->setParameter('user', $userId)
            ->getSingleColumnResult();

        return match (true) {
            [] === $roles => null,
            $roles[0] instanceof Role => $roles[0],
            default => Role::from($roles[0]),
        };
    }

    public function organisationOf(string $userId): ?Organisation
    {
        $role = $this->roleOf($userId);
        if (!$role instanceof Role) {
            return null;
        }

        return new Organisation($this->firm->find()?->name() ?? self::PRODUCT_NAME, $role);
    }
}
