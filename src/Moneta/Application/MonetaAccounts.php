<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Moneta\Application;

use Foresi\Moneta\Domain\InvalidMonetaConnection;
use Foresi\Moneta\Domain\MonetaAccount;

interface MonetaAccounts
{
    /**
     * @throws InvalidMonetaConnection if there is no such account
     */
    public function get(string $id): MonetaAccount;

    /**
     * The account as it is stored now, read again and locked for the transaction it is called in,
     * or null when it is gone.
     */
    public function current(string $id): ?MonetaAccount;

    /**
     * @return list<MonetaAccount> by IBAN
     */
    public function ofConnection(string $connectionId): array;

    /**
     * @return list<MonetaAccount> the accounts with sync enabled
     */
    public function syncing(): array;

    public function syncingIban(string $iban): ?MonetaAccount;

    /**
     * Locks every account of the IBAN until the transaction ends, so a check of which
     * account syncs it and the switch that follows are not raced by another one.
     */
    public function lockIban(string $iban): void;

    public function add(MonetaAccount $account): void;

    public function remove(MonetaAccount $account): void;
}
