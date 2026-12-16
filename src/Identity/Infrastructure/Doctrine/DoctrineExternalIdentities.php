<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Identity\Infrastructure\Doctrine;

use Doctrine\ORM\EntityManagerInterface;
use Foresi\Identity\Application\Provider\ExternalIdentities;
use Foresi\Identity\Domain\ExternalIdentity;

/**
 * Like passkey, external_identity has no foreign key to app_user or sign_in_provider: a person
 * is never deleted, and removing a provider removes its links here first.
 */
final readonly class DoctrineExternalIdentities implements ExternalIdentities
{
    public function __construct(private EntityManagerInterface $entityManager)
    {
    }

    public function of(string $userId): array
    {
        return $this->entityManager->getRepository(ExternalIdentity::class)->findBy(['userId' => $userId], ['linkedAt' => 'ASC', 'id' => 'ASC']);
    }

    public function bySubject(string $issuer, string $subject): ?ExternalIdentity
    {
        return $this->entityManager->getRepository(ExternalIdentity::class)->findOneBy(['issuer' => $issuer, 'subject' => $subject]);
    }

    public function ofProvider(string $providerId): array
    {
        return $this->entityManager->getRepository(ExternalIdentity::class)->findBy(['providerId' => $providerId], ['linkedAt' => 'ASC', 'id' => 'ASC']);
    }

    public function removeOfProvider(string $providerId): void
    {
        // One by one, so the audit records each removal.
        foreach ($this->entityManager->getRepository(ExternalIdentity::class)->findBy(['providerId' => $providerId]) as $identity) {
            $this->entityManager->remove($identity);
        }
        $this->entityManager->flush();
    }

    public function save(ExternalIdentity $identity): void
    {
        $this->entityManager->persist($identity);
        $this->entityManager->flush();
    }

    public function remove(ExternalIdentity $identity): void
    {
        $this->entityManager->remove($identity);
        $this->entityManager->flush();
    }
}
