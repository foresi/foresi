<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\CashFlow\Application;

use Foresi\CashFlow\Contract\BalanceCheckpoints;
use Foresi\CashFlow\Domain\Checkpoint;
use Foresi\Instance\Application\InstanceClock;
use Foresi\Party\Application\FirmBankAccounts;
use Foresi\Party\Application\UnknownFirmBankAccount;
use Foresi\Party\Domain\FirmBankAccount;
use Foresi\Shared\Application\TransactionalWork;
use Foresi\Shared\Domain\Money;
use Psr\Clock\ClockInterface;

/**
 * Records the balance of a bank account without a user, for the modules that
 * hold a trusted source of it (BalanceCheckpoints), and finds or corrects the
 * checkpoint of a day for the hand-entered ones of BalanceWrites too.
 */
final readonly class RecordBalanceCheckpoint implements BalanceCheckpoints
{
    public function __construct(
        private CashFlowStore $store,
        private FirmBankAccounts $accounts,
        private InstanceClock $instanceClock,
        private ClockInterface $clock,
        private TransactionalWork $transaction,
    ) {
    }

    public function record(string $bankAccountId, \DateTimeImmutable $on, Money $amount): void
    {
        $this->transaction->run(function () use ($bankAccountId, $on, $amount): void {
            try {
                $account = $this->accounts->get($bankAccountId);
            } catch (UnknownFirmBankAccount $unknown) {
                throw new \InvalidArgumentException('The firm has no bank account with this id.', $unknown->getCode(), previous: $unknown);
            }
            if (!$amount->currency()->equals($account->currency())) {
                throw new \InvalidArgumentException(\sprintf('The account keeps %s; a balance in %s is refused.', $account->currency()->code(), $amount->currency()->code()));
            }
            $day = PlannedItemRules::day($on->format('Y-m-d'), $this->instanceClock->timezone(), 'on');
            if ($day > $this->instanceClock->today()) {
                throw new \InvalidArgumentException('A balance is recorded for today or a day before.');
            }
            $this->store($account, $day, $amount);
        });
    }

    /**
     * The checkpoint of the account's day, made or corrected. The caller has
     * checked the account, the day and the currency, and runs it inside a
     * transaction.
     */
    public function store(FirmBankAccount $account, \DateTimeImmutable $day, Money $amount): Checkpoint
    {
        $checkpoint = $this->store->checkpoint($account, $day);
        if ($checkpoint instanceof Checkpoint) {
            $checkpoint->correct($amount, $this->clock->now());
        } else {
            $checkpoint = new Checkpoint($account, $day, $amount, $this->clock->now());
            $this->store->add($checkpoint);
        }

        return $checkpoint;
    }
}
