<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\CashFlow\Contract;

use Foresi\Shared\Domain\Money;

/**
 * The balances of the firm's bank accounts that start the cash flow forecast,
 * recorded by another module from a trusted source, such as a bank statement
 * (ADR 0033). It needs no signed-in user, and it runs inside the caller's
 * transaction when there is one.
 */
interface BalanceCheckpoints
{
    /**
     * The balance of a firm bank account at the end of $on. There is one per
     * account and day; a second record of the day corrects it, also one a
     * person entered. The day is read as written in $on, without converting
     * its zone.
     *
     * @throws \InvalidArgumentException for an unknown account, a day after today (in the instance's zone), or another currency than the account's
     */
    public function record(string $bankAccountId, \DateTimeImmutable $on, Money $amount): void;
}
