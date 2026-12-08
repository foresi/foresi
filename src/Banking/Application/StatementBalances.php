<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Banking\Application;

use Foresi\Shared\Domain\Money;

/**
 * Where the closing balance of a stored statement goes, such as the cash flow
 * with its balance checkpoints, kept apart from the intake: the intake says what
 * the bank stated, and this decides what to do with it. Without such a module
 * NoStatementBalances answers and the balance is not kept.
 *
 * It runs in the transaction of the intake and never refuses a statement.
 */
interface StatementBalances
{
    /**
     * The balance at the end of $on of the firm bank account, as a stored statement closed.
     * The day is the one the statement states, read as written in $on without
     * converting its zone.
     */
    public function closed(string $accountId, \DateTimeImmutable $on, Money $balance): void;
}
