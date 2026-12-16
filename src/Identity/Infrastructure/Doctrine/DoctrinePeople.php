<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Identity\Infrastructure\Doctrine;

use Doctrine\ORM\EntityManagerInterface;
use Foresi\Identity\Application\People;
use Foresi\Identity\Application\Person;
use Foresi\Identity\Domain\Membership;
use Foresi\Identity\Domain\Role;
use Foresi\Shared\Domain\Id;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * The people of the organisation; an erased user (ADR 0058) is listed as a
 * former user, without the address that stands in for theirs.
 */
final readonly class DoctrinePeople implements People
{
    public function __construct(private EntityManagerInterface $entityManager, private TranslatorInterface $translator)
    {
    }

    public function all(): array
    {
        /** @var list<Membership> $memberships */
        $memberships = $this->entityManager->createQuery('SELECT m, u, p FROM '.Membership::class.' m JOIN m.user u LEFT JOIN m.party p ORDER BY u.displayName ASC, m.id ASC')->getResult();
        $people = array_map(fn (Membership $membership): Person => new Person(
            $membership->id(),
            $membership->user()->id(),
            $membership->user()->isErased() ? $this->translator->trans('people.former_user') : $membership->user()->displayName(),
            $membership->user()->isErased() ? '' : $membership->user()->email(),
            $membership->role(),
            $membership->party()?->id(),
            $membership->party()?->displayName(),
            $membership->user()->hasTwoFactor(),
            $membership->isActive(),
        ), $memberships);
        // Active people first; the query already sorted by name.
        usort($people, static fn (Person $a, Person $b): int => $b->active <=> $a->active);

        return $people;
    }

    public function membership(string $id): ?Membership
    {
        return $this->entityManager->getRepository(Membership::class)->findOneBy(['id' => $id]);
    }

    public function memberships(array $ids): array
    {
        $memberships = [];
        foreach (array_chunk(array_values(array_unique(array_filter($ids, Id::isValid(...)))), 1000) as $chunk) {
            /** @var list<Membership> $found */
            $found = $this->entityManager->createQuery('SELECT m FROM '.Membership::class.' m WHERE m.id IN (:ids)')->setParameter('ids', $chunk)->getResult();
            foreach ($found as $membership) {
                $memberships[$membership->id()] = $membership;
            }
        }

        return $memberships;
    }

    public function membershipOf(string $userId): ?Membership
    {
        return $this->entityManager->getRepository(Membership::class)->findOneBy(['user' => $userId]);
    }

    public function activeOwners(): int
    {
        return (int) $this->entityManager->createQuery('SELECT COUNT(m.id) FROM '.Membership::class.' m WHERE m.role = :role AND m.disabledAt IS NULL')
            ->setParameter('role', Role::Owner)
            ->getSingleScalarResult();
    }

    public function add(Membership $membership): void
    {
        $this->entityManager->persist($membership);
    }

    public function flush(): void
    {
        $this->entityManager->flush();
    }
}
