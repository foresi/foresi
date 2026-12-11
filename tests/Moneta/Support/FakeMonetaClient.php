<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Tests\Moneta\Support;

use Foresi\Moneta\Application\Api\MonetaAccountInfo;
use Foresi\Moneta\Application\Api\MonetaBalance;
use Foresi\Moneta\Application\Api\MonetaEntry;
use Foresi\Moneta\Application\MonetaClient;
use Foresi\Moneta\Application\MonetaFailure;
use Foresi\Shared\Domain\Money;

/**
 * Answers for one token what the test says the bank would; no network.
 */
final class FakeMonetaClient implements MonetaClient
{
    public ?MonetaFailure $failure = null;
    public ?\DateTimeImmutable $expiry = null;

    /** @var list<MonetaAccountInfo> */
    public array $accounts = [];

    /** @var array<string, list<MonetaEntry>> the booked entries by account id */
    public array $entries = [];

    /** @var array<string, MonetaBalance> the closing balance by account id */
    public array $balances = [];

    /** @var array<string, Money> the balance by account id that the bank dates at the instant of the request, as the live API does */
    public array $liveBalances = [];

    /** The instant of the request, which the test moves with the clock. */
    public ?\DateTimeImmutable $at = null;

    /** @var array<string, MonetaFailure> what reading the entries of an account fails with */
    public array $entryFailures = [];

    /** @var ?\DateTimeImmutable the oldest day the token may read: older asks for the client's approval */
    public ?\DateTimeImmutable $oldestAllowed = null;

    /** @var list<array{string, string, string}> every read of entries: the account id, the first and the last day */
    public array $reads = [];

    /** @var list<string> the tokens that were used, in the order they were */
    public array $tokens = [];

    public int $introspections = 0;

    /** What happens elsewhere while the entries are read, such as an owner replacing the token. */
    public ?\Closure $whileReading = null;

    public function expiry(#[\SensitiveParameter] string $token): ?\DateTimeImmutable
    {
        ++$this->introspections;
        $this->tokens[] = $token;
        if ($this->failure instanceof MonetaFailure) {
            throw $this->failure;
        }

        return $this->expiry;
    }

    public function accounts(#[\SensitiveParameter] string $token): array
    {
        if ($this->failure instanceof MonetaFailure) {
            throw $this->failure;
        }

        return $this->accounts;
    }

    public function balance(#[\SensitiveParameter] string $token, string $accountId): ?MonetaBalance
    {
        if (isset($this->liveBalances[$accountId])) {
            return new MonetaBalance($this->liveBalances[$accountId], $this->at);
        }

        return $this->balances[$accountId] ?? null;
    }

    public function bookedEntries(#[\SensitiveParameter] string $token, string $accountId, \DateTimeImmutable $from, \DateTimeImmutable $to): array
    {
        $this->tokens[] = $token;
        $this->reads[] = [$accountId, $from->format('Y-m-d'), $to->format('Y-m-d')];
        if ($this->whileReading instanceof \Closure) {
            ($this->whileReading)();
        }
        if (isset($this->entryFailures[$accountId])) {
            throw $this->entryFailures[$accountId];
        }
        if ($this->oldestAllowed instanceof \DateTimeImmutable && $from->format('Y-m-d') < $this->oldestAllowed->format('Y-m-d')) {
            throw MonetaFailure::historyNeedsApproval($this->oldestAllowed);
        }

        return array_values(array_filter(
            $this->entries[$accountId] ?? [],
            static fn (MonetaEntry $entry): bool => $entry->bookedOn->format('Y-m-d') >= $from->format('Y-m-d') && $entry->bookedOn->format('Y-m-d') <= $to->format('Y-m-d'),
        ));
    }
}
