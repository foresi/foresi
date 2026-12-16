<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Privacy\Application\Erasure\Ledger;

/**
 * The erasures that ran, kept apart from the database where the backup of
 * the data directories carries them (ADR 0064), so an erasure outlives the
 * restore of a database from before it. Append only.
 */
interface ErasureLedger
{
    /**
     * Adds the line once its erasure is stored.
     *
     * @throws \RuntimeException when the line could not be written
     */
    public function append(LedgerLine $line): void;

    /**
     * Every line, oldest first.
     *
     * @return iterable<LedgerLine>
     *
     * @throws \RuntimeException when the ledger cannot be read or a line is not valid
     */
    public function lines(): iterable;
}
