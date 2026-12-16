<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Party\Infrastructure\Doctrine;

use Doctrine\ORM\EntityManagerInterface;
use Foresi\Party\Contract\RestrictedContacts;
use Foresi\Party\Domain\Party;

final readonly class DoctrineRestrictedContacts implements RestrictedContacts
{
    private const int BATCH = 500;

    public function __construct(private EntityManagerInterface $em)
    {
    }

    public function of(array $partyIds, \DateTimeImmutable $today): array
    {
        $restricted = [];
        foreach (array_chunk(array_values(array_unique($partyIds)), self::BATCH) as $batch) {
            foreach ($this->parties($batch) as $party) {
                if ($party->isRestricted($today)) {
                    $restricted[] = $party->id();
                }
            }
        }

        return $restricted;
    }

    public function restrict(array $partyIds, \DateTimeImmutable $at, ?\DateTimeImmutable $until): void
    {
        foreach (array_chunk(array_values(array_unique($partyIds)), self::BATCH) as $batch) {
            foreach ($this->parties($batch) as $party) {
                $party->restrict($at, $until);
            }
        }
    }

    /**
     * @param list<string> $ids
     *
     * @return list<Party>
     */
    private function parties(array $ids): array
    {
        /* @var list<Party> */
        return $this->em->createQuery('SELECT p FROM '.Party::class.' p WHERE p.id IN (:ids)')->setParameter('ids', $ids)->getResult();
    }
}
