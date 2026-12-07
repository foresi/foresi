<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Tests\Banking\Integration\CashFlow;

use Foresi\Banking\Integration\CashFlow\CashFlowStatementBalances;
use Foresi\CashFlow\Contract\BalanceCheckpoints;
use Foresi\Shared\Domain\Currency;
use Foresi\Shared\Domain\Money;
use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;

/**
 * A closing balance the cash flow refuses is logged with what it was about, and
 * the statement goes on.
 */
final class CashFlowStatementBalancesTest extends TestCase
{
    public function testARefusedBalanceIsLoggedWithItsAccountDayAndReason(): void
    {
        $checkpoints = new class implements BalanceCheckpoints {
            public function record(string $bankAccountId, \DateTimeImmutable $on, Money $amount): void
            {
                throw new \InvalidArgumentException('A balance is recorded for today or a day before.');
            }
        };
        $logger = new class extends AbstractLogger {
            /** @var list<array{string, string, array<mixed>}> */
            public array $records = [];

            public function log($level, \Stringable|string $message, array $context = []): void
            {
                $this->records[] = [\is_string($level) ? $level : '', (string) $message, $context];
            }
        };

        (new CashFlowStatementBalances($checkpoints, $logger))->closed('account-1', new \DateTimeImmutable('2026-12-08 00:00:00'), Money::of('10.00', Currency::of('CZK')));

        self::assertSame([[
            'warning',
            'The closing balance of a statement was not recorded as a checkpoint.',
            ['account' => 'account-1', 'on' => '2026-12-08', 'reason' => 'A balance is recorded for today or a day before.'],
        ]], $logger->records);
    }
}
