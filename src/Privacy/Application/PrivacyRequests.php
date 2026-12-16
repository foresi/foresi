<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Privacy\Application;

use Foresi\Privacy\Domain\ErasedRecord;
use Foresi\Privacy\Domain\ErasureRun;
use Foresi\Privacy\Domain\HistoryErasure;
use Foresi\Privacy\Domain\PrivacyRequest;
use Foresi\Privacy\Domain\RequestState;

/**
 * The requests of people about their data.
 */
interface PrivacyRequests
{
    public function add(PrivacyRequest $request): void;

    public function get(string $id): ?PrivacyRequest;

    /**
     * @return list<PrivacyRequest> the open ones by due day, the closed ones the last closed first; all when null
     */
    public function list(?RequestState $state = null): array;

    /**
     * @return list<PrivacyRequest> the requests about this user, the last received first
     */
    public function ofUser(string $userId): array;

    /**
     * @return list<PrivacyRequest> those whose stored export expired by then
     */
    public function exportsExpiredBy(\DateTimeImmutable $now): array;

    public function addErased(ErasedRecord $record): void;

    /**
     * @return list<ErasedRecord> what the erasure of the request did last with each record, by module, record and id
     */
    public function erasedOf(string $requestId): array;

    /**
     * The records retained until a day before today and not erased since,
     * the latest row of each, by request.
     *
     * @return list<ErasedRecord>
     */
    public function retentionEnded(\DateTimeImmutable $today): array;

    public function addHistoryErasure(HistoryErasure $erasure): void;

    /**
     * How many entries of the audit log the erasure of the request redacted.
     */
    public function historyErasures(string $requestId): int;

    public function addRun(ErasureRun $run): void;

    /**
     * @param list<string> $ids the ids of runs, such as those of the erasure ledger's lines
     *
     * @return list<string> those of them that ran or were applied here
     */
    public function knownRuns(array $ids): array;

    /**
     * The last erasure run of the request, whose person it erased.
     */
    public function lastRun(string $requestId): ?ErasureRun;
}
