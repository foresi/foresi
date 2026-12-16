<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Privacy\Domain;

use Doctrine\ORM\Mapping as ORM;
use Foresi\Shared\Contract\Privacy\NotPersonalData;
use Foresi\Shared\Domain\Id;

/**
 * One entry of the audit log the erasure of a request redacted (ADR 0062):
 * which entry, of which entity, which of its fields, when and by whom. Never
 * a value, neither the erased one nor what replaced it, so it may be kept
 * as long as the firm must show what it did (Art. 5(2)). Written once,
 * never changed.
 */
#[ORM\Entity(readOnly: true)]
#[ORM\Table(name: 'privacy_erasure')]
#[ORM\Index(name: 'idx_privacy_erasure_request', columns: ['request_id'])]
#[ORM\Index(name: 'idx_privacy_erasure_entry', columns: ['audit_entry_id'])]
class HistoryErasure
{
    #[ORM\Id]
    #[ORM\Column(type: 'guid')]
    private string $id;

    /**
     * @param list<string> $fields the fields of the entry whose values were replaced
     */
    public function __construct(
        #[ORM\Column(name: 'request_id', type: 'guid')]
        private string $requestId,
        #[ORM\Column(name: 'audit_entry_id', type: 'guid')]
        private string $auditEntryId,
        #[ORM\Column(name: 'entity_class', type: 'string', length: 255)]
        #[NotPersonalData]
        private string $entityClass,
        #[ORM\Column(name: 'entity_id', type: 'string', length: 64)]
        #[NotPersonalData]
        private string $entityId,
        #[ORM\Column(type: 'json')]
        #[NotPersonalData]
        private array $fields,
        #[ORM\Column(name: 'erased_at', type: 'datetime_immutable')]
        private \DateTimeImmutable $erasedAt,
        #[ORM\Column(name: 'erased_by', type: 'guid', nullable: true)]
        private ?string $erasedBy,
    ) {
        if ([] === $fields) {
            throw new \DomainException('A redaction of the history names the fields it replaced.');
        }
        $this->id = Id::generate();
    }

    public function id(): string
    {
        return $this->id;
    }

    public function requestId(): string
    {
        return $this->requestId;
    }

    public function auditEntryId(): string
    {
        return $this->auditEntryId;
    }

    public function entityClass(): string
    {
        return $this->entityClass;
    }

    public function entityId(): string
    {
        return $this->entityId;
    }

    /**
     * @return list<string>
     */
    public function fields(): array
    {
        return $this->fields;
    }

    public function erasedAt(): \DateTimeImmutable
    {
        return $this->erasedAt;
    }

    public function erasedBy(): ?string
    {
        return $this->erasedBy;
    }
}
