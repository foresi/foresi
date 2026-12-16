<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Privacy\Domain;

use Doctrine\ORM\Mapping as ORM;
use Foresi\Shared\Contract\Privacy\ErasureResult;
use Foresi\Shared\Contract\Privacy\NotPersonalData;
use Foresi\Shared\Contract\Privacy\RecordErasure;
use Foresi\Shared\Domain\Id;

/**
 * What the erasure of a request did with one record of a module (ADR 0058):
 * erased, deleted, or retained on a legal basis until a day. Ids only, never
 * a value that was erased, so the firm can show what it did (Art. 5(2)) and
 * do it again after a restore. Written once, never changed.
 */
#[ORM\Entity(readOnly: true)]
#[ORM\Table(name: 'privacy_erased_record')]
#[ORM\Index(name: 'idx_privacy_erased_record_request', columns: ['request_id'])]
#[ORM\Index(name: 'idx_privacy_erased_record_retained', columns: ['result', 'retained_until'])]
class ErasedRecord
{
    #[ORM\Id]
    #[ORM\Column(type: 'guid')]
    private string $id;

    public function __construct(
        #[ORM\Column(name: 'request_id', type: 'guid')]
        private string $requestId,
        #[ORM\Column(type: 'string', length: 64)]
        #[NotPersonalData]
        private string $module,
        #[ORM\Column(type: 'string', length: 64)]
        #[NotPersonalData]
        private string $record,
        #[ORM\Column(name: 'record_id', type: 'string', length: 64)]
        #[NotPersonalData]
        private string $recordId,
        #[ORM\Column(type: 'string', length: 16, enumType: ErasureResult::class)]
        #[NotPersonalData]
        private ErasureResult $result,
        #[ORM\Column(name: 'retained_until', type: 'date_immutable', nullable: true)]
        private ?\DateTimeImmutable $retainedUntil,
        #[ORM\Column(name: 'legal_basis', type: 'string', length: 255, nullable: true)]
        #[NotPersonalData]
        private ?string $legalBasis,
        #[ORM\Column(name: 'erased_at', type: 'datetime_immutable')]
        private \DateTimeImmutable $erasedAt,
    ) {
        $this->id = Id::generate();
    }

    public static function of(string $requestId, string $module, RecordErasure $erasure, \DateTimeImmutable $at): self
    {
        return new self($requestId, $module, $erasure->record, $erasure->id, $erasure->result, $erasure->retainedUntil, null === $erasure->legalBasis ? null : mb_substr($erasure->legalBasis, 0, 255), $at);
    }

    public function id(): string
    {
        return $this->id;
    }

    public function requestId(): string
    {
        return $this->requestId;
    }

    public function module(): string
    {
        return $this->module;
    }

    public function record(): string
    {
        return $this->record;
    }

    public function recordId(): string
    {
        return $this->recordId;
    }

    public function result(): ErasureResult
    {
        return $this->result;
    }

    public function retainedUntil(): ?\DateTimeImmutable
    {
        return $this->retainedUntil;
    }

    public function legalBasis(): ?string
    {
        return $this->legalBasis;
    }

    public function erasedAt(): \DateTimeImmutable
    {
        return $this->erasedAt;
    }

    public function toErasure(): RecordErasure
    {
        return match ($this->result) {
            ErasureResult::Erased => RecordErasure::erased($this->record, $this->recordId),
            ErasureResult::Deleted => RecordErasure::deleted($this->record, $this->recordId),
            ErasureResult::Retained => RecordErasure::retained($this->record, $this->recordId, $this->legalBasis ?? '', $this->retainedUntil),
            ErasureResult::Kept => RecordErasure::kept($this->record, $this->recordId),
        };
    }
}
