<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Tests\Banking\Integration\CashFlow;

use Foresi\Banking\Contract\BankStatement;
use Foresi\Banking\Contract\MovementDirection;
use Foresi\Banking\Contract\MovementProvenance;
use Foresi\Banking\Contract\ParsedMovement;
use Foresi\Banking\Contract\StatementFile;
use Foresi\Banking\Contract\StatementIntake;
use Foresi\CashFlow\Application\CashFlowStore;
use Foresi\CashFlow\Contract\BalanceCheckpoints;
use Foresi\CashFlow\Domain\Checkpoint;
use Foresi\Party\Domain\FirmBankAccount;
use Foresi\Shared\Domain\Currency;
use Foresi\Shared\Domain\Money;
use Foresi\Tests\Banking\Support\BankingTestCase;
use Symfony\Component\Clock\Clock;
use Symfony\Component\Clock\MockClock;

/**
 * A stored statement with a period end and a closing balance gives the cash flow
 * the balance of that day.
 */
final class StatementBalanceCheckpointTest extends BankingTestCase
{
    private StatementIntake $intake;

    protected function setUp(): void
    {
        parent::setUp();
        Clock::set(new MockClock('2026-12-07 10:00:00', 'UTC'));
        $this->intake = self::getContainer()->get(StatementIntake::class);
    }

    public function testTheClosingBalanceOfAStoredStatementIsTheCheckpointOfItsLastDay(): void
    {
        $this->intake->submit($this->statement('2026-12-05', '50000.00'), $this->uploaded(), new StatementFile('december.json', 'bytes'));

        self::assertSame(5000000, $this->checkpointOf('2026-12-05')?->amount()->minor());
    }

    public function testTheSameFileAgainRecordsNoSecondCheckpoint(): void
    {
        $file = new StatementFile('december.json', 'bytes');
        $statement = $this->statement('2026-12-05', '50000.00');
        $this->intake->submit($statement, $this->uploaded(), $file);
        self::getContainer()->get(BalanceCheckpoints::class)->record($this->account->id(), new \DateTimeImmutable('2026-12-05'), Money::of('49000.00', Currency::of('CZK')));

        $this->intake->submit($statement, $this->uploaded(), $file);

        self::assertSame(4900000, $this->checkpointOf('2026-12-05')?->amount()->minor());
    }

    public function testAStatementWithoutAPeriodEndRecordsNoCheckpoint(): void
    {
        $this->intake->submit($this->statement(null, '50000.00'), $this->uploaded());

        self::assertSame(0, $this->checkpointCount());
    }

    public function testAStatementWithoutAClosingBalanceRecordsNoCheckpoint(): void
    {
        $this->intake->submit($this->statement('2026-12-05', null), $this->uploaded());

        self::assertSame(0, $this->checkpointCount());
    }

    public function testAPeriodEndAfterTodayRefusesTheCheckpointButNotTheIntake(): void
    {
        $result = $this->intake->submit($this->statement('2026-12-20', '50000.00', [$this->entry()]), $this->uploaded());

        self::assertCount(1, $result->recorded);
        self::assertSame(0, $this->checkpointCount());
    }

    private function checkpointOf(string $day): ?Checkpoint
    {
        $this->em->clear();
        $account = $this->em->find(FirmBankAccount::class, $this->account->id());
        self::assertNotNull($account);

        return self::getContainer()->get(CashFlowStore::class)->checkpoint($account, new \DateTimeImmutable($day, new \DateTimeZone('Europe/Prague')));
    }

    private function checkpointCount(): int
    {
        $count = $this->em->getConnection()->fetchOne('SELECT COUNT(*) FROM cash_flow_checkpoint');

        return is_numeric($count) ? (int) $count : -1;
    }

    private function uploaded(): MovementProvenance
    {
        return MovementProvenance::uploaded('test.json', '01963c5e-0000-7000-8000-0000000000aa');
    }

    /**
     * @param list<ParsedMovement> $entries
     */
    private function statement(?string $to, ?string $closing, array $entries = []): BankStatement
    {
        $czk = Currency::of('CZK');

        return new BankStatement(
            $this->account->iban(),
            $czk,
            $entries,
            null,
            null,
            new \DateTimeImmutable('2026-12-01'),
            null === $to ? null : new \DateTimeImmutable($to),
            null,
            null === $closing ? null : Money::of($closing, $czk),
        );
    }

    private function entry(): ParsedMovement
    {
        return new ParsedMovement(MovementDirection::Incoming, Money::of('10.00', Currency::of('CZK')), $this->account->iban(), '123456789/0800', null, 'Example Customer a.s.', new \DateTimeImmutable('2026-12-02'), null, null, null, 'Payment', 'L-1');
    }
}
