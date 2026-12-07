<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Moneta\Application;

use Foresi\Moneta\Domain\MonetaAccount;

interface MonetaAccounts
{
    /**
     * @return list<MonetaAccount> by IBAN
     */
    public function ofConnection(string $connectionId): array;

    /**
     * @return list<MonetaAccount> the accounts with sync enabled
     */
    public function syncing(): array;

    public function syncingIban(string $iban): ?MonetaAccount;

    public function add(MonetaAccount $account): void;

    public function remove(MonetaAccount $account): void;
}
