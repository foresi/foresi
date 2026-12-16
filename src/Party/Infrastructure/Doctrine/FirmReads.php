<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Party\Infrastructure\Doctrine;

use Doctrine\Bundle\DoctrineBundle\Attribute\AsDoctrineListener;
use Doctrine\ORM\Event\OnClearEventArgs;
use Doctrine\ORM\Event\PostPersistEventArgs;
use Doctrine\ORM\Event\PostRemoveEventArgs;
use Doctrine\ORM\Event\PostUpdateEventArgs;
use Doctrine\ORM\Events;
use Foresi\Party\Domain\LegalEntity;
use Symfony\Contracts\Service\ResetInterface;

/**
 * The firms read in this request: a page asks for the firm of the instance many times, for
 * its name, its VAT status and its country. They are dropped when a firm is saved, when the
 * entity manager is cleared and between requests (kernel.reset), so a worker never carries
 * one request's firm into the next. Firms the entity manager no longer holds, as after a failed
 * unit of work replaced it, are read again.
 */
#[AsDoctrineListener(event: Events::postPersist)]
#[AsDoctrineListener(event: Events::postUpdate)]
#[AsDoctrineListener(event: Events::postRemove)]
#[AsDoctrineListener(event: Events::onClear)]
final class FirmReads implements ResetInterface
{
    /** @var list<LegalEntity>|null */
    private ?array $firms = null;

    /**
     * @param \Closure(): list<LegalEntity> $read
     * @param \Closure(object): bool        $managed whether the entity manager holds a firm
     *
     * @return list<LegalEntity>
     */
    public function all(\Closure $read, \Closure $managed): array
    {
        if (null === $this->firms || !array_all($this->firms, $managed)) {
            $this->firms = $read();
        }

        return $this->firms;
    }

    public function reset(): void
    {
        $this->firms = null;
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

    // The firms read are detached by a clear: read them again, managed.
    public function onClear(OnClearEventArgs $args): void
    {
        $this->reset();
    }

    private function forget(object $entity): void
    {
        if ($entity instanceof LegalEntity) {
            $this->reset();
        }
    }
}
