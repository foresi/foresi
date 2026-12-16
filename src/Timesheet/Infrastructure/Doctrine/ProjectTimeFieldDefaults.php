<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Timesheet\Infrastructure\Doctrine;

use Doctrine\Bundle\DoctrineBundle\Attribute\AsDoctrineListener;
use Doctrine\ORM\Event\PrePersistEventArgs;
use Doctrine\ORM\Events;
use Foresi\Timesheet\Domain\ProjectTimeFields;
use Foresi\Work\Contract\ProjectRef;

/**
 * A new project bills its time by default when it is for a client, as Harvest
 * starts a client's project billable; one without a client keeps the field
 * unset, which bills nothing by default. The fields are made when the project
 * is persisted, before its use case writes the custom fields it was created
 * with, so a value given then, false included, wins. It listens to every entity
 * persisted, as the project is Work's, named here by its contract alone.
 */
#[AsDoctrineListener(event: Events::prePersist)]
final readonly class ProjectTimeFieldDefaults
{
    public function prePersist(PrePersistEventArgs $event): void
    {
        $project = $event->getObject();
        if (!$project instanceof ProjectRef || !$project->client() instanceof \Foresi\Party\Contract\PartyRef) {
            return;
        }
        $em = $event->getObjectManager();
        if (!$em->getUnitOfWork()->tryGetById($project->id(), ProjectTimeFields::class) instanceof ProjectTimeFields) {
            $em->persist(new ProjectTimeFields($project->id(), true));
        }
    }
}
