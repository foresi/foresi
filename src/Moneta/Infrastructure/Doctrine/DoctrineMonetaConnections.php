<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Moneta\Infrastructure\Doctrine;

use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Query;
use Foresi\Moneta\Application\MonetaConnections;
use Foresi\Moneta\Domain\InvalidMonetaConnection;
use Foresi\Moneta\Domain\MonetaConnection;

final readonly class DoctrineMonetaConnections implements MonetaConnections
{
    public function __construct(private EntityManagerInterface $em)
    {
    }

    public function get(string $id): MonetaConnection
    {
        return $this->em->find(MonetaConnection::class, $id)
            ?? throw new InvalidMonetaConnection('There is no such MONETA connection.');
    }

    public function current(string $id): ?MonetaConnection
    {
        $found = $this->em->createQueryBuilder()
            ->select('c')
            ->from(MonetaConnection::class, 'c')
            ->where('c.id = :id')
            ->setParameter('id', $id)
            ->getQuery()
            ->setHint(Query::HINT_REFRESH, true)
            ->setLockMode(LockMode::PESSIMISTIC_WRITE)
            ->getOneOrNullResult();

        return $found instanceof MonetaConnection ? $found : null;
    }

    public function all(): array
    {
        return $this->em->createQueryBuilder()
            ->select('c')
            ->from(MonetaConnection::class, 'c')
            ->orderBy('c.connectedAt', \SortDirection::Ascending)
            ->addOrderBy('c.id', \SortDirection::Ascending)
            ->getQuery()
            ->getResult();
    }

    public function add(MonetaConnection $connection): void
    {
        $this->em->persist($connection);
    }

    public function remove(MonetaConnection $connection): void
    {
        $this->em->remove($connection);
    }
}
