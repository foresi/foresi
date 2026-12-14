<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Instance\Infrastructure\Upgrade;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Psr\Clock\ClockInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\LockInterface;
use Symfony\Component\Lock\PersistingStoreInterface;
use Symfony\Component\Lock\Store\DoctrineDbalPostgreSqlStore;
use Symfony\Component\Lock\Store\FlockStore;

/**
 * One upgrade of a database at a time. On PostgreSQL it is an advisory lock of
 * the database itself, so two containers or hosts that start together see it
 * whatever their file systems are. SQLite lives on one host, so a file lock in
 * the share directory does there. The lock goes with the process, so one that
 * dies never leaves it behind.
 */
final readonly class UpgradeLock
{
    public const string RESOURCE = 'foresi-upgrade';

    public function __construct(
        private Connection $connection,
        #[Autowire(param: 'kernel.share_dir')]
        private string $shareDir,
        private ClockInterface $clock,
    ) {
    }

    /**
     * Takes the lock, waiting for another upgrade up to the given seconds.
     * Null when the other upgrade still runs after that.
     */
    public function acquire(int $waitSeconds): ?LockInterface
    {
        $lock = new LockFactory($this->store())->createLock(self::RESOURCE, null, false);
        $until = $this->clock->now()->getTimestamp() + max(0, $waitSeconds);
        while (!$lock->acquire()) {
            if ($this->clock->now()->getTimestamp() >= $until) {
                return null;
            }
            sleep(1);
        }

        return $lock;
    }

    /**
     * The store this database's upgrades meet in; a test holds the lock through it.
     */
    public function store(): PersistingStoreInterface
    {
        if ($this->connection->getDatabasePlatform() instanceof PostgreSQLPlatform) {
            return new DoctrineDbalPostgreSqlStore($this->connection);
        }

        return new FlockStore($this->shareDir.'/lock');
    }
}
