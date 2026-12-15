<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Work\Contract;

/**
 * The joins and the condition that keep a DQL query to the work the person sees
 * (since module API 4.0). Add the joins after the FROM of the query and the
 * condition after its own, then bind each parameter by its name; Doctrine infers
 * its type, a list of ids included. Both are empty when the person sees
 * everything. The joins use aliases of their own, starting with "vs".
 */
final readonly class SeenDql
{
    /**
     * @param array<string, bool|string|list<string>> $parameters by name
     */
    public function __construct(public string $joins, public string $where, public array $parameters)
    {
    }

    /** A condition nothing meets, for a person who may see none of it. */
    public static function nothing(): self
    {
        return new self('', ' AND 1 = 0', []);
    }
}
