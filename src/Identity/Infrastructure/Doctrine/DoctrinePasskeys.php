<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Identity\Infrastructure\Doctrine;

use Doctrine\ORM\EntityManagerInterface;
use Foresi\Identity\Application\Passkey\Passkeys;
use Foresi\Identity\Domain\Passkey;

final readonly class DoctrinePasskeys implements Passkeys
{
    public function __construct(private EntityManagerInterface $entityManager)
    {
    }

    public function of(string $userId): array
    {
        return $this->entityManager->getRepository(Passkey::class)->findBy(['userId' => $userId], ['createdAt' => 'ASC', 'id' => 'ASC']);
    }

    public function count(string $userId): int
    {
        return $this->entityManager->getRepository(Passkey::class)->count(['userId' => $userId]);
    }

    public function byCredentialId(string $credentialId): ?Passkey
    {
        return $this->entityManager->getRepository(Passkey::class)->findOneBy(['credentialId' => $credentialId]);
    }

    public function save(Passkey $passkey): void
    {
        $this->entityManager->persist($passkey);
        $this->entityManager->flush();
    }

    public function remove(Passkey $passkey): void
    {
        $this->entityManager->remove($passkey);
        $this->entityManager->flush();
    }
}
