<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Tests\Moneta\Support;

use Foresi\Moneta\Application\Api\MonetaAccountInfo;
use Foresi\Moneta\Application\Api\MonetaBalance;
use Foresi\Moneta\Application\MonetaClient;
use Foresi\Moneta\Application\MonetaFailure;

/**
 * Answers for one token what the test says the bank would; no network.
 */
final class FakeMonetaClient implements MonetaClient
{
    public ?MonetaFailure $failure = null;
    public ?\DateTimeImmutable $expiry = null;

    /** @var list<MonetaAccountInfo> */
    public array $accounts = [];

    public function expiry(#[\SensitiveParameter] string $token): ?\DateTimeImmutable
    {
        $this->failure instanceof MonetaFailure && throw $this->failure;

        return $this->expiry;
    }

    public function accounts(#[\SensitiveParameter] string $token): array
    {
        $this->failure instanceof MonetaFailure && throw $this->failure;

        return $this->accounts;
    }

    public function balance(#[\SensitiveParameter] string $token, string $accountId): ?MonetaBalance
    {
        return null;
    }

    public function bookedEntries(#[\SensitiveParameter] string $token, string $accountId, \DateTimeImmutable $from, \DateTimeImmutable $to): array
    {
        return [];
    }
}
