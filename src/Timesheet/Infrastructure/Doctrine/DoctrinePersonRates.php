<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Timesheet\Infrastructure\Doctrine;

use Doctrine\ORM\EntityManagerInterface;
use Foresi\Shared\Domain\Id;
use Foresi\Timesheet\Application\PersonRateStore;
use Foresi\Timesheet\Domain\PersonRate;

final readonly class DoctrinePersonRates implements PersonRateStore
{
    public function __construct(private EntityManagerInterface $entityManager)
    {
    }

    public function of(string $membershipId): ?PersonRate
    {
        return Id::isValid($membershipId) ? $this->entityManager->getRepository(PersonRate::class)->findOneBy(['membership' => $membershipId]) : null;
    }

    public function ofMany(array $membershipIds): array
    {
        $ids = array_values(array_filter($membershipIds, Id::isValid(...)));
        $rates = [];
        if ([] !== $ids) {
            foreach ($this->entityManager->getRepository(PersonRate::class)->findBy(['membership' => $ids]) as $rate) {
                $rates[$rate->membershipId()] = $rate;
            }
        }

        return $rates;
    }

    public function add(PersonRate $rate): void
    {
        $this->entityManager->persist($rate);
    }

    public function remove(PersonRate $rate): void
    {
        $this->entityManager->remove($rate);
    }
}
