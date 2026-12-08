<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Tests\Banking\Application;

use Foresi\Banking\Application\StatementBalances;
use Foresi\Banking\Contract\BankStatement;
use Foresi\Banking\Contract\MovementProvenance;
use Foresi\Banking\Contract\StatementFile;
use Foresi\Banking\Contract\StatementIntake;
use Foresi\Shared\Domain\Currency;
use Foresi\Shared\Domain\Money;
use Foresi\Tests\Banking\Support\BankingTestCase;

/**
 * What the intake hands to StatementBalances, and when.
 */
final class IntakeStatementBalancesTest extends BankingTestCase
{
    private SpyStatementBalances $spy;

    protected function setUp(): void
    {
        parent::setUp();
        $this->spy = new SpyStatementBalances();
        self::getContainer()->set(StatementBalances::class, $this->spy);
    }

    public function testAStoredStatementHandsItsAccountItsPeriodEndAndItsClosingBalance(): void
    {
        $this->intake()->submit($this->statement('2026-11-30', '1234.50'), $this->uploaded(), new StatementFile('november.json', 'bytes'));

        self::assertSame([[$this->account->id(), '2026-11-30', 123450, 'CZK']], $this->spy->closed);
    }

    public function testTheSameFileAgainHandsNothing(): void
    {
        $file = new StatementFile('november.json', 'bytes');
        $this->intake()->submit($this->statement('2026-11-30', '1234.50'), $this->uploaded(), $file);

        $this->intake()->submit($this->statement('2026-11-30', '1234.50'), $this->uploaded(), $file);

        self::assertCount(1, $this->spy->closed);
    }

    public function testWithoutAPeriodEndOrAClosingBalanceNothingIsHanded(): void
    {
        $this->intake()->submit($this->statement(null, '1234.50'), $this->uploaded());
        $this->intake()->submit($this->statement('2026-11-30', null), $this->uploaded());

        self::assertSame([], $this->spy->closed);
    }

    private function intake(): StatementIntake
    {
        return self::getContainer()->get(StatementIntake::class);
    }

    private function uploaded(): MovementProvenance
    {
        return MovementProvenance::uploaded('test.json', '01963c5e-0000-7000-8000-0000000000aa');
    }

    private function statement(?string $to, ?string $closing): BankStatement
    {
        $czk = Currency::of('CZK');

        return new BankStatement($this->account->iban(), $czk, [], null, null, new \DateTimeImmutable('2026-11-01'), null === $to ? null : new \DateTimeImmutable($to), null, null === $closing ? null : Money::of($closing, $czk));
    }
}

/**
 * Remembers what the intake handed over.
 */
final class SpyStatementBalances implements StatementBalances
{
    /** @var list<array{string, string, int, string}> */
    public array $closed = [];

    public function closed(string $accountId, \DateTimeImmutable $on, Money $balance): void
    {
        $this->closed[] = [$accountId, $on->format('Y-m-d'), $balance->minor(), $balance->currency()->code()];
    }
}
