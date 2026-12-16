<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Party\Application\Query;

use Foresi\Party\Application\BankAccountRefusal;
use Foresi\Party\Application\BankAccountRefused;
use Foresi\Party\Application\FirmBankAccounts;
use Foresi\Party\Application\InstanceFirm;
use Foresi\Party\Application\NoFirmYet;
use Foresi\Party\Application\UnknownFirmBankAccount;
use Foresi\Party\Domain\FirmBankAccount;
use Foresi\Shared\Application\ActorRole;

/**
 * The firm's bank accounts for its owner, as the bank settings page lists them:
 * the primary one first, then by position, the archived ones included.
 */
final readonly class FirmBankAccountList
{
    private const string GUID = '~^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$~Di';

    public function __construct(private InstanceFirm $firm, private FirmBankAccounts $accounts, private ActorRole $role)
    {
    }

    /**
     * @return list<FirmBankAccount>
     *
     * @throws BankAccountRefused with OwnerOnly for anyone but the owner
     * @throws NoFirmYet          before the first-run setup
     */
    public function all(): array
    {
        $this->denyUnlessOwner();
        $this->firm->get();

        return $this->accounts->all(true);
    }

    /**
     * @throws BankAccountRefused     with OwnerOnly for anyone but the owner
     * @throws UnknownFirmBankAccount also for an unknown account
     */
    public function one(string $id): FirmBankAccount
    {
        $this->denyUnlessOwner();
        // The id is a guid: anything else names no account, and the storage would refuse it.
        if (1 !== preg_match(self::GUID, $id)) {
            throw new UnknownFirmBankAccount();
        }

        return $this->accounts->get($id);
    }

    private function denyUnlessOwner(): void
    {
        if (!$this->role->isOwner()) {
            throw new BankAccountRefused(BankAccountRefusal::OwnerOnly);
        }
    }
}
