<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Moneta\Application;

use Foresi\Moneta\Application\Api\MonetaAccountInfo;
use Foresi\Moneta\Application\Api\MonetaBalance;
use Foresi\Moneta\Application\Api\MonetaEntry;

/**
 * The read-only part of the MONETA API the module uses. Every call takes the
 * access token of one connection; nothing here ever sends anything but a GET.
 */
interface MonetaClient
{
    /**
     * @throws MonetaFailure
     */
    public function expiry(#[\SensitiveParameter] string $token): ?\DateTimeImmutable;

    /**
     * @return list<MonetaAccountInfo> every page
     *
     * @throws MonetaFailure
     */
    public function accounts(#[\SensitiveParameter] string $token): array;

    /**
     * The closing booked balance (CLBD) only.
     *
     * @throws MonetaFailure
     */
    public function balance(#[\SensitiveParameter] string $token, string $accountId): ?MonetaBalance;

    /**
     * Booked entries only, every page, in the bank's order.
     *
     * @return list<MonetaEntry>
     *
     * @throws MonetaFailure
     */
    public function bookedEntries(#[\SensitiveParameter] string $token, string $accountId, \DateTimeImmutable $from, \DateTimeImmutable $to): array;
}
