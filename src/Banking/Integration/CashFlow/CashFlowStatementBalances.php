<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Banking\Integration\CashFlow;

use Foresi\Banking\Application\StatementBalances;
use Foresi\CashFlow\Contract\BalanceCheckpoints;
use Foresi\Shared\Domain\Money;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\AsAlias;

/**
 * The closing balance of a stored statement is the balance the forecast starts
 * from: it becomes the checkpoint of the statement's last day. A balance the cash
 * flow refuses, such as one of a day after today, is logged and left out: the
 * statement and its movements are taken all the same. Replaces
 * NoStatementBalances when Cash flow is installed.
 */
#[AsAlias(StatementBalances::class)]
final readonly class CashFlowStatementBalances implements StatementBalances
{
    public function __construct(private BalanceCheckpoints $checkpoints, private LoggerInterface $logger)
    {
    }

    public function closed(string $accountId, \DateTimeImmutable $on, Money $balance): void
    {
        try {
            $this->checkpoints->record($accountId, $on, $balance);
        } catch (\InvalidArgumentException $refused) {
            $this->logger->warning('The closing balance of a statement was not recorded as a checkpoint.', [
                'account' => $accountId,
                'on' => $on->format('Y-m-d'),
                'reason' => $refused->getMessage(),
            ]);
        }
    }
}
