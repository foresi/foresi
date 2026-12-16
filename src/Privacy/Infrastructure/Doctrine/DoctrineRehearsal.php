<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Privacy\Infrastructure\Doctrine;

use Doctrine\ORM\EntityManagerInterface;
use Doctrine\Persistence\ManagerRegistry;
use Foresi\Privacy\Application\Erasure\Rehearsal;
use Foresi\Shared\Application\Event\EventOutbox;

/**
 * The work runs and is flushed in a transaction that is then rolled back;
 * the entity manager is reset, as after a failed unit of work, so nothing
 * the work changed in memory stays either.
 */
final readonly class DoctrineRehearsal implements Rehearsal
{
    public function __construct(
        private EntityManagerInterface $em,
        private ManagerRegistry $registry,
        private EventOutbox $outbox,
    ) {
    }

    public function rehearse(callable $work): mixed
    {
        if ($this->em->getConnection()->isTransactionActive()) {
            throw new \LogicException('A rehearsal runs on its own, outside another transaction.');
        }
        $connection = $this->em->getConnection();
        $connection->beginTransaction();
        try {
            $result = $work();
            $this->em->flush();
        } finally {
            $connection->rollBack();
            $this->outbox->rolledBack();
            $this->registry->resetManager();
        }

        return $result;
    }
}
