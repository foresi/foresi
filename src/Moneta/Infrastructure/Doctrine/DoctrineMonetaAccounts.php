<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Moneta\Infrastructure\Doctrine;

use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Query;
use Foresi\Moneta\Application\MonetaAccounts;
use Foresi\Moneta\Domain\InvalidMonetaConnection;
use Foresi\Moneta\Domain\MonetaAccount;

final readonly class DoctrineMonetaAccounts implements MonetaAccounts
{
    public function __construct(private EntityManagerInterface $em)
    {
    }

    public function get(string $id): MonetaAccount
    {
        return $this->em->find(MonetaAccount::class, $id)
            ?? throw new InvalidMonetaConnection('There is no such MONETA account.');
    }

    public function current(string $id): ?MonetaAccount
    {
        $found = $this->em->createQueryBuilder()
            ->select('a')
            ->from(MonetaAccount::class, 'a')
            ->where('a.id = :id')
            ->setParameter('id', $id)
            ->getQuery()
            ->setHint(Query::HINT_REFRESH, true)
            ->setLockMode(LockMode::PESSIMISTIC_WRITE)
            ->getOneOrNullResult();

        return $found instanceof MonetaAccount ? $found : null;
    }

    public function ofConnection(string $connectionId): array
    {
        return $this->em->createQueryBuilder()
            ->select('a')
            ->from(MonetaAccount::class, 'a')
            ->where('IDENTITY(a.connection) = :connection')
            ->setParameter('connection', $connectionId)
            ->orderBy('a.iban', \SortDirection::Ascending)
            ->getQuery()
            ->getResult();
    }

    public function syncing(): array
    {
        return $this->em->createQueryBuilder()
            ->select('a')
            ->from(MonetaAccount::class, 'a')
            ->where('a.syncEnabled = true')
            ->orderBy('a.iban', \SortDirection::Ascending)
            ->getQuery()
            ->getResult();
    }

    public function syncingIban(string $iban): ?MonetaAccount
    {
        return $this->em->getRepository(MonetaAccount::class)->findOneBy(['iban' => $iban, 'syncEnabled' => true]);
    }

    public function lockIban(string $iban): void
    {
        $this->em->createQueryBuilder()
            ->select('a')
            ->from(MonetaAccount::class, 'a')
            ->where('a.iban = :iban')
            ->setParameter('iban', $iban)
            ->orderBy('a.id')
            ->getQuery()
            ->setLockMode(LockMode::PESSIMISTIC_WRITE)
            ->getResult();
    }

    public function add(MonetaAccount $account): void
    {
        $this->em->persist($account);
    }

    public function remove(MonetaAccount $account): void
    {
        $this->em->remove($account);
    }
}
