<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Privacy\Domain;

use Doctrine\ORM\Mapping as ORM;
use Foresi\Shared\Contract\Privacy\NotPersonalData;

/**
 * One erasure that ran (ADR 0064): the erasure a request confirmed, or the
 * one that ended the periods of its retained records. Its id is the id of
 * its line in the erasure ledger file, so after a restore the runs the
 * database lacks are those to apply again. Ids only, written once.
 */
#[ORM\Entity(readOnly: true)]
#[ORM\Table(name: 'privacy_erasure_run')]
#[ORM\Index(name: 'idx_privacy_erasure_run_request', columns: ['request_id'])]
class ErasureRun
{
    /**
     * @param list<string> $partyIds the contacts of the person erased
     * @param list<string> $userIds  the users of the person erased
     */
    public function __construct(
        #[ORM\Id]
        #[ORM\Column(type: 'guid')]
        private string $id,
        #[ORM\Column(name: 'request_id', type: 'guid')]
        private string $requestId,
        #[ORM\Column(type: 'string', length: 16, enumType: ErasureRunKind::class)]
        private ErasureRunKind $kind,
        #[ORM\Column(name: 'party_ids', type: 'json')]
        #[NotPersonalData]
        private array $partyIds,
        #[ORM\Column(name: 'user_ids', type: 'json')]
        #[NotPersonalData]
        private array $userIds,
        #[ORM\Column(name: 'ran_at', type: 'datetime_immutable')]
        private \DateTimeImmutable $ranAt,
        #[ORM\Column(name: 'replayed_at', type: 'datetime_immutable', nullable: true)]
        private ?\DateTimeImmutable $replayedAt = null,
    ) {
    }

    public function id(): string
    {
        return $this->id;
    }

    public function requestId(): string
    {
        return $this->requestId;
    }

    public function kind(): ErasureRunKind
    {
        return $this->kind;
    }

    /**
     * @return list<string>
     */
    public function partyIds(): array
    {
        return $this->partyIds;
    }

    /**
     * @return list<string>
     */
    public function userIds(): array
    {
        return $this->userIds;
    }

    public function ranAt(): \DateTimeImmutable
    {
        return $this->ranAt;
    }

    /**
     * When the run was applied again from the ledger after a restore; null when it ran here.
     */
    public function replayedAt(): ?\DateTimeImmutable
    {
        return $this->replayedAt;
    }
}
