<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Banking\Infrastructure\Column;

use Foresi\Banking\Application\StatementGap;
use Foresi\Banking\Domain\ReceivedStatement;

/**
 * A bank statement as a row of the Statements tab: the statement, the chain it is of, the
 * account as the screen names it, its number or the bank's id, and the gaps said on it.
 */
final readonly class StatementRow
{
    /**
     * @param list<StatementGap> $gaps
     */
    public function __construct(
        public ReceivedStatement $statement,
        public int $chain,
        public string $account,
        public ?string $number,
        public array $gaps,
    ) {
    }
}
