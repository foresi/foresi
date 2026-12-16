<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Identity\Infrastructure\Doctrine;

use Doctrine\ORM\EntityManagerInterface;
use Foresi\Identity\Application\Provider\SignInProviders;
use Foresi\Identity\Domain\SignInProvider;

final readonly class DoctrineSignInProviders implements SignInProviders
{
    public function __construct(private EntityManagerInterface $entityManager)
    {
    }

    public function all(): array
    {
        return $this->entityManager->getRepository(SignInProvider::class)->findBy([], ['createdAt' => 'ASC', 'id' => 'ASC']);
    }

    public function get(string $id): ?SignInProvider
    {
        return $this->entityManager->find(SignInProvider::class, $id);
    }

    public function byIssuer(string $issuer): ?SignInProvider
    {
        return $this->entityManager->getRepository(SignInProvider::class)->findOneBy(['issuer' => $issuer]);
    }

    public function save(SignInProvider $provider): void
    {
        $this->entityManager->persist($provider);
        $this->entityManager->flush();
    }

    public function remove(SignInProvider $provider): void
    {
        $this->entityManager->remove($provider);
        $this->entityManager->flush();
    }
}
