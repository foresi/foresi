<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Moneta\Infrastructure\Doctrine;

use Doctrine\ORM\EntityManagerInterface;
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

    public function all(): array
    {
        return $this->em->createQueryBuilder()
            ->select('c')
            ->from(MonetaConnection::class, 'c')
            ->orderBy('c.connectedAt', 'ASC')
            ->addOrderBy('c.id', 'ASC')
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
