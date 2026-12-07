<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Identity\Contract;

/**
 * The people who own the active organisation, for a module that has to tell
 * them something by mail, such as a connection that stopped working.
 */
interface Owners
{
    /**
     * Owners whose membership is active, with the language they read in.
     *
     * @return list<array{email: string, locale: string}>
     */
    public function list(): array;
}
