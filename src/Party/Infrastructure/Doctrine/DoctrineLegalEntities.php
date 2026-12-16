<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Party\Infrastructure\Doctrine;

use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Doctrine\ORM\EntityManagerInterface;
use Foresi\Party\Application\LegalEntities;
use Foresi\Party\Application\UnknownLegalEntity;
use Foresi\Party\Domain\LegalEntity;

/**
 * The firms in Doctrine. The list of them is read once a request (FirmReads).
 */
final readonly class DoctrineLegalEntities implements LegalEntities
{
    /** A write that changes nothing: SQLite has no row lock, but a write takes the database's, as PostgreSQL takes the row's. */
    private const string LOCK = 'UPDATE legal_entity SET name = name WHERE id = :id';

    public function __construct(private EntityManagerInterface $em, private FirmReads $reads)
    {
    }

    public function all(): array
    {
        /* @var list<LegalEntity> */
        return $this->reads->all(fn (): array => $this->em->createQuery('SELECT f FROM '.LegalEntity::class.' f ORDER BY f.name, f.id')->getResult(), $this->em->contains(...));
    }

    public function get(string $id): LegalEntity
    {
        $firm = $this->em->createQuery('SELECT f FROM '.LegalEntity::class.' f WHERE f.id = :id')->setParameter('id', $id)->getOneOrNullResult();

        return $firm instanceof LegalEntity ? $firm : throw new UnknownLegalEntity();
    }

    public function lock(string $id): LegalEntity
    {
        $locked = $this->em->getConnection()->executeStatement(self::LOCK, ['id' => $id]);
        if (1 !== $locked) {
            throw new UnknownLegalEntity();
        }

        return $this->get($id);
    }

    /**
     * PostgreSQL locks the table against another writer, which waits; readers go
     * on. SQLite takes the database's write lock with a write that changes nothing.
     */
    public function lockForSetUp(): void
    {
        $connection = $this->em->getConnection();
        $connection->executeStatement($connection->getDatabasePlatform() instanceof PostgreSQLPlatform
            ? 'LOCK TABLE legal_entity IN SHARE ROW EXCLUSIVE MODE'
            : 'DELETE FROM legal_entity WHERE 1 = 0');
    }

    public function add(LegalEntity $firm): void
    {
        $this->em->persist($firm);
    }
}
