<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Moneta\Application;

use Foresi\Identity\Application\OwnerCheck;
use Foresi\Moneta\Domain\InvalidMonetaConnection;
use Foresi\Moneta\Domain\MonetaAccount;
use Foresi\Party\Application\FirmBankAccounts;
use Foresi\Shared\Application\TransactionalWork;
use Psr\Clock\ClockInterface;

/**
 * Switches the reading of a MONETA account on and off. Only an account the
 * token sees, whose IBAN is an active bank account of the firm and is read
 * through no other connection, is read.
 */
final readonly class AccountSync
{
    public function __construct(
        private MonetaAccounts $accounts,
        private FirmBankAccounts $firmAccounts,
        private OwnerCheck $owner,
        private TransactionalWork $transaction,
        private ClockInterface $clock,
    ) {
    }

    /**
     * @throws MonetaRefused
     */
    public function enable(string $accountId): void
    {
        $this->denyUnlessOwner();
        $today = \DateTimeImmutable::createFromInterface($this->clock->now())->setTime(0, 0);

        $this->transaction->run(function () use ($accountId, $today): void {
            $account = $this->account($accountId);
            if ($account->isUnseen()) {
                throw new MonetaRefused('account_not_visible');
            }
            $firm = $this->firmAccounts->ofIban($account->iban());
            if (!$firm instanceof \Foresi\Party\Domain\FirmBankAccount) {
                throw new MonetaRefused('no_firm_account');
            }
            if ($firm->isArchived()) {
                throw new MonetaRefused('firm_account_archived');
            }
            $this->accounts->lockIban($account->iban());
            $other = $this->accounts->syncingIban($account->iban());
            if ($other instanceof MonetaAccount && $other->id() !== $account->id()) {
                throw new MonetaRefused('iban_synced_elsewhere');
            }
            $account->enableSync($today);
        });
    }

    /**
     * @throws MonetaRefused
     */
    public function disable(string $accountId): void
    {
        $this->denyUnlessOwner();
        $this->transaction->run(function () use ($accountId): void {
            $this->account($accountId)->disableSync();
        });
    }

    private function denyUnlessOwner(): void
    {
        if (!$this->owner->isOwner()) {
            throw new MonetaRefused('not_owner');
        }
    }

    private function account(string $id): MonetaAccount
    {
        try {
            return $this->accounts->get($id);
        } catch (InvalidMonetaConnection) {
            throw new MonetaRefused('unknown');
        }
    }
}
