<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Acme\Fleet\Integration\Tags;

use Acme\Fleet\Domain\Vehicle;
use Doctrine\ORM\EntityManagerInterface;
use Foresi\Identity\Contract\StaffCheck;
use Foresi\Tags\Contract\TagAuditRoot;
use Foresi\Tags\Contract\TagTarget;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

/**
 * The vehicles carry the firm's tags when foresi/tags is installed (module API
 * 3.18): the staff who see the fleet tag its vehicles, and each change of a
 * vehicle's tags is in the vehicle's history.
 */
final readonly class VehicleTags implements TagTarget
{
    public const string KIND = 'acme_fleet_vehicle';

    public function __construct(private EntityManagerInterface $em, private StaffCheck $staff, private UrlGeneratorInterface $urls)
    {
    }

    public function kinds(): array
    {
        return [self::KIND];
    }

    public function kindLabel(string $kind): string
    {
        return 'Vehicles';
    }

    public function canSee(string $kind, string $id): bool
    {
        return $this->staff->isStaff() && $this->vehicle($id) instanceof Vehicle;
    }

    public function canTag(string $kind, string $id): bool
    {
        return $this->canSee($kind, $id);
    }

    public function label(string $kind, string $id): ?string
    {
        return $this->vehicle($id)?->name();
    }

    public function url(string $kind, string $id): ?string
    {
        return $this->urls->generate('acme_fleet_vehicles');
    }

    public function auditRoot(string $kind, string $id): ?TagAuditRoot
    {
        return new TagAuditRoot(Vehicle::class, $id);
    }

    public function tagsChanged(string $kind, string $id): void
    {
        // The fleet keeps no copy of the tags, so there is nothing to refresh.
    }

    private function vehicle(string $id): ?Vehicle
    {
        return $this->em->find(Vehicle::class, $id);
    }
}
