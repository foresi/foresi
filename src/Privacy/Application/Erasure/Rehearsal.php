<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Privacy\Application\Erasure;

/**
 * Runs work in a transaction that is rolled back whatever it did, so the
 * owner sees what an erasure would do before confirming it.
 */
interface Rehearsal
{
    /**
     * @template T
     *
     * @param callable(): T $work
     *
     * @return T what the work returned; nothing it changed is kept
     */
    public function rehearse(callable $work): mixed;
}
