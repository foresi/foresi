<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Tests\Banking\Support;

use Foresi\Banking\Application\BankMovements;
use Foresi\Banking\Application\MovementFilter;
use Foresi\Banking\Application\MovementInput;
use Foresi\Banking\Application\MovementRow;
use Foresi\Banking\Application\Query\MovementSliceFilter;
use Foresi\Banking\Domain\BankMovement;

/**
 * The movement store, writing every account lock and every added movement, in
 * order: "lockAccount:" with the account id, "add:" with the movement id.
 */
final class LoggingBankMovements implements BankMovements
{
    /** @var list<string> */
    public array $entries = [];

    public function __construct(private readonly BankMovements $movements)
    {
    }

    public function get(string $id): BankMovement
    {
        return $this->movements->get($id);
    }

    public function lock(string $id): BankMovement
    {
        return $this->movements->lock($id);
    }

    public function lockAccount(string $accountId): void
    {
        $this->entries[] = 'lockAccount:'.$accountId;
        $this->movements->lockAccount($accountId);
    }

    public function add(BankMovement $movement): void
    {
        $this->entries[] = 'add:'.$movement->id();
        $this->movements->add($movement);
    }

    public function fingerprintTakenByOther(string $fingerprint, string $sourceId, ?string $inboundMessageId, ?string $statementId = null): bool
    {
        return $this->movements->fingerprintTakenByOther($fingerprint, $sourceId, $inboundMessageId, $statementId);
    }

    public function referenceKnown(string $accountId, string $sourceId, string $reference): bool
    {
        return $this->movements->referenceKnown($accountId, $sourceId, $reference);
    }

    public function corroborationCandidates(MovementInput $input): array
    {
        return $this->movements->corroborationCandidates($input);
    }

    public function anyOnAccount(string $accountId): bool
    {
        return $this->movements->anyOnAccount($accountId);
    }

    public function unmatchedIncoming(): int
    {
        return $this->movements->unmatchedIncoming();
    }

    public function accounts(): array
    {
        return $this->movements->accounts();
    }

    public function count(MovementFilter $filter): int
    {
        return $this->movements->count($filter);
    }

    public function slice(MovementSliceFilter $filter, ?string $afterId, int $limit): array
    {
        return $this->movements->slice($filter, $afterId, $limit);
    }

    public function row(string $id): MovementRow
    {
        return $this->movements->row($id);
    }

    public function counts(string $text, array $views): array
    {
        return $this->movements->counts($text, $views);
    }

    public function rows(MovementFilter $filter, int $offset, int $limit): array
    {
        return $this->movements->rows($filter, $offset, $limit);
    }
}
