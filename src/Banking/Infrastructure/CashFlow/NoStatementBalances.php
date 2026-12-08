<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Banking\Infrastructure\CashFlow;

use Foresi\Banking\Application\StatementBalances;
use Foresi\Shared\Domain\Money;

/**
 * Nothing keeps the closing balance of a statement when no module that does, such
 * as Cash flow, is installed: the statement stores it, and that is all.
 */
final readonly class NoStatementBalances implements StatementBalances
{
    public function closed(string $accountId, \DateTimeImmutable $on, Money $balance): void
    {
    }
}
