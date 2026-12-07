<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Moneta\Application;

use Foresi\Moneta\Domain\MonetaConnection;

/**
 * Tells the owners of the organisation that a MONETA token is about to expire or has stopped
 * working. A mail that cannot go out is logged and never thrown.
 */
interface WarningMails
{
    /**
     * @return bool whether at least one owner was mailed
     */
    public function expiring(MonetaConnection $connection, int $days): bool;

    /**
     * @return bool whether at least one owner was mailed
     */
    public function broken(MonetaConnection $connection): bool;
}
