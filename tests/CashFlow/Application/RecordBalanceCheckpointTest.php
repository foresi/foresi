<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Tests\CashFlow\Application;

use Foresi\CashFlow\Application\BalanceWrites;
use Foresi\CashFlow\Application\CashFlowStore;
use Foresi\CashFlow\Application\RecordCheckpointInput;
use Foresi\CashFlow\Contract\BalanceCheckpoints;
use Foresi\CashFlow\Domain\Checkpoint;
use Foresi\Party\Domain\FirmBankAccount;
use Foresi\Shared\Domain\Currency;
use Foresi\Shared\Domain\Money;
use Foresi\Tests\CashFlow\Support\CashFlowTestCase;

/**
 * Another module records the balance of a bank account from a trusted source,
 * such as a bank statement, with no one signed in.
 */
final class RecordBalanceCheckpointTest extends CashFlowTestCase
{
    public function testARecordCreatesTheCheckpointOfThatDay(): void
    {
        $this->clock->modify('2026-12-07 10:00:00');
        $this->checkpoints()->record($this->account->id(), new \DateTimeImmutable('2026-12-05'), Money::of('12345.67', Currency::of('CZK')));

        $this->em->clear();
        $account = $this->em->find(FirmBankAccount::class, $this->account->id());
        self::assertInstanceOf(FirmBankAccount::class, $account);
        $stored = self::getContainer()->get(CashFlowStore::class)->checkpoint($account, new \DateTimeImmutable('2026-12-05', new \DateTimeZone('Europe/Prague')));
        self::assertInstanceOf(Checkpoint::class, $stored);
        self::assertTrue(Money::of('12345.67', Currency::of('CZK'))->equals($stored->amount()));
    }

    public function testASecondRecordOfTheDayCorrectsIt(): void
    {
        $this->clock->modify('2026-12-07 10:00:00');
        $this->checkpoints()->record($this->account->id(), new \DateTimeImmutable('2026-12-05'), Money::of('100.00', Currency::of('CZK')));
        $this->checkpoints()->record($this->account->id(), new \DateTimeImmutable('2026-12-05'), Money::of('250.50', Currency::of('CZK')));

        $this->em->clear();
        $stored = $this->em->getRepository(Checkpoint::class)->findAll();
        self::assertCount(1, $stored);
        self::assertSame(25050, $stored[0]->amount()->minor());
    }

    public function testARecordOverwritesAHandEnteredCheckpointOfTheSameDay(): void
    {
        $this->clock->modify('2026-12-07 10:00:00');
        self::getContainer()->get(BalanceWrites::class)->checkpoint(new RecordCheckpointInput($this->account->id(), '2026-12-05', '1.00'));
        $this->checkpoints()->record($this->account->id(), new \DateTimeImmutable('2026-12-05'), Money::of('999.00', Currency::of('CZK')));

        $this->em->clear();
        $stored = $this->em->getRepository(Checkpoint::class)->findAll();
        self::assertCount(1, $stored);
        self::assertSame(99900, $stored[0]->amount()->minor());
    }

    public function testTodayIsTaken(): void
    {
        $this->clock->modify('2026-12-07 10:00:00');
        $this->checkpoints()->record($this->account->id(), new \DateTimeImmutable('2026-12-07'), Money::of('42.00', Currency::of('CZK')));

        $this->em->clear();
        $stored = $this->em->getRepository(Checkpoint::class)->findAll();
        self::assertCount(1, $stored);
        self::assertSame(4200, $stored[0]->amount()->minor());
    }

    public function testADayAfterTodayIsRefused(): void
    {
        $this->clock->modify('2026-12-07 10:00:00');

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessageIsOrContains('A balance is recorded for today');
        $this->checkpoints()->record($this->account->id(), new \DateTimeImmutable('2026-12-08'), Money::of('1.00', Currency::of('CZK')));
    }

    public function testAnotherCurrencyIsRefused(): void
    {
        $this->clock->modify('2026-12-07 10:00:00');

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessageIsOrContains('The account keeps CZK');
        $this->checkpoints()->record($this->account->id(), new \DateTimeImmutable('2026-12-05'), Money::of('1.00', Currency::of('EUR')));
    }

    public function testAnUnknownAccountIsRefused(): void
    {
        $this->clock->modify('2026-12-07 10:00:00');

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessageIsOrContains('The firm has no bank account');
        $this->checkpoints()->record('0198a4f0-8b1e-7000-8000-000000000001', new \DateTimeImmutable('2026-12-05'), Money::of('1.00', Currency::of('CZK')));
    }

    private function checkpoints(): BalanceCheckpoints
    {
        return self::getContainer()->get(BalanceCheckpoints::class);
    }
}
