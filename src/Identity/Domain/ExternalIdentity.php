<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Identity\Domain;

use Doctrine\ORM\Mapping as ORM;
use Foresi\Audit\Domain\Audited;
use Foresi\Audit\Domain\AuditExcluded;
use Foresi\Shared\Contract\Privacy\NotPersonalData;
use Foresi\Shared\Contract\Privacy\PersonalData;
use Foresi\Shared\Domain\Id;

/**
 * A person's account at a sign-in provider, linked to their Foresi account
 * (ADR 0060). It is the provider's issuer and the subject the provider gives
 * the person, which never changes and is never reused; on Microsoft Entra ID
 * also the directory (tid). The e-mail is what the provider said when the link
 * was made, shown to tell links apart and never used to find anyone: a
 * provider's e-mail can be changed by whoever runs it (nOAuth).
 */
#[ORM\Entity]
#[ORM\Table(name: 'external_identity')]
#[ORM\Index(name: 'idx_external_identity_user', columns: ['user_id'])]
#[ORM\Index(name: 'idx_external_identity_provider', columns: ['provider_id'])]
#[ORM\UniqueConstraint(name: 'uniq_external_identity_subject', columns: ['issuer', 'subject'])]
class ExternalIdentity implements Audited
{
    /** OpenID Connect allows a subject of at most 255 ASCII characters (Core 1.0, 2). */
    public const int SUBJECT_MAX_LENGTH = 255;
    public const int EMAIL_MAX_LENGTH = 255;

    #[ORM\Id]
    #[ORM\Column(type: 'guid')]
    private string $id;

    #[AuditExcluded]
    #[ORM\Column(name: 'last_used_at', type: 'datetime_immutable', nullable: true)]
    private ?\DateTimeImmutable $lastUsedAt = null;

    public function __construct(
        #[ORM\Column(name: 'user_id', type: 'guid')]
        private string $userId,
        #[ORM\Column(name: 'provider_id', type: 'guid')]
        private string $providerId,
        #[NotPersonalData]
        #[ORM\Column(type: 'string', length: SignInProvider::URL_MAX_LENGTH)]
        private string $issuer,
        /** The provider's identifier of the person: pseudonymous, but it points at them. */
        #[PersonalData]
        #[ORM\Column(type: 'string', length: self::SUBJECT_MAX_LENGTH)]
        private string $subject,
        /** The directory of the firm on Microsoft Entra ID, not of the person. */
        #[NotPersonalData]
        #[ORM\Column(name: 'tenant_id', type: 'string', length: 64, nullable: true)]
        private ?string $tenantId,
        #[PersonalData]
        #[ORM\Column(name: 'email_at_link', type: 'string', length: self::EMAIL_MAX_LENGTH, nullable: true)]
        private ?string $emailAtLink,
        #[ORM\Column(name: 'linked_at', type: 'datetime_immutable')]
        private \DateTimeImmutable $linkedAt,
    ) {
        if ('' === $issuer || '' === $subject || \strlen($subject) > self::SUBJECT_MAX_LENGTH) {
            throw new \InvalidArgumentException('An identity needs its issuer and a subject of at most 255 characters.');
        }
        if (null !== $emailAtLink && ('' === $emailAtLink || mb_strlen($emailAtLink) > self::EMAIL_MAX_LENGTH)) {
            $this->emailAtLink = null;
        }
        if ('' === $tenantId) {
            $this->tenantId = null;
        }
        $this->id = Id::generate();
    }

    /**
     * Whether a sign-in's claims are this identity: the same issuer and subject, and on a
     * provider that names directories, the same directory.
     */
    public function matches(string $issuer, string $subject, ?string $tenantId): bool
    {
        return $issuer === $this->issuer && $subject === $this->subject && (null === $this->tenantId || $tenantId === $this->tenantId);
    }

    public function used(\DateTimeImmutable $at): void
    {
        $this->lastUsedAt = $at;
    }

    public function id(): string
    {
        return $this->id;
    }

    public function userId(): string
    {
        return $this->userId;
    }

    public function providerId(): string
    {
        return $this->providerId;
    }

    public function issuer(): string
    {
        return $this->issuer;
    }

    public function subject(): string
    {
        return $this->subject;
    }

    public function tenantId(): ?string
    {
        return $this->tenantId;
    }

    public function emailAtLink(): ?string
    {
        return $this->emailAtLink;
    }

    public function linkedAt(): \DateTimeImmutable
    {
        return $this->linkedAt;
    }

    public function lastUsedAt(): ?\DateTimeImmutable
    {
        return $this->lastUsedAt;
    }
}
