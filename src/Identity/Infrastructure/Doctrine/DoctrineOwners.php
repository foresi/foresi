<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Identity\Infrastructure\Doctrine;

use Doctrine\ORM\EntityManagerInterface;
use Foresi\Identity\Contract\Owners;
use Foresi\Identity\Domain\Membership;
use Foresi\Identity\Domain\Role;

/**
 * The owners from the memberships; a deactivated membership is left out.
 */
final readonly class DoctrineOwners implements Owners
{
    public function __construct(private EntityManagerInterface $entityManager)
    {
    }

    public function list(): array
    {
        /** @var list<array{email: string, locale: string}> $rows */
        $rows = $this->entityManager
            ->createQuery('SELECT u.email AS email, u.locale AS locale FROM '.Membership::class.' m JOIN m.user u WHERE m.role = :role AND m.disabledAt IS NULL ORDER BY u.email')
            ->setParameter('role', Role::Owner)
            ->getArrayResult();

        return $rows;
    }
}
