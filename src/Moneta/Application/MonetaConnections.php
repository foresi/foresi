<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Moneta\Application;

use Foresi\Moneta\Domain\MonetaConnection;

interface MonetaConnections
{
    /**
     * @throws \DomainException if there is no such connection
     */
    public function get(string $id): MonetaConnection;

    /**
     * @return list<MonetaConnection> the oldest first
     */
    public function all(): array;

    public function add(MonetaConnection $connection): void;

    public function remove(MonetaConnection $connection): void;
}
