<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Privacy\Contract;

use Foresi\Shared\Contract\Privacy\RecordErasure;

/**
 * How a personal data source retains a record the law makes the firm keep:
 * with the period and the legal basis of the firm's country, to the last day
 * its period runs. Foresi provides it.
 *
 * @since module API 4.2
 */
interface Retention
{
    /**
     * The erasure of a record kept, not erased: until the end of its period
     * counted from its date, or without an end when its date or its
     * country's period is unknown.
     *
     * @param string $record the kind of record, as the source names it, such as "invoice"
     */
    public function retained(string $record, string $id, RetainedDocument $document, ?\DateTimeImmutable $dated): RecordErasure;
}
