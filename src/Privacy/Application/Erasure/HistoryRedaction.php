<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Privacy\Application\Erasure;

use Foresi\Shared\Contract\Privacy\DataSubject;

/**
 * Redacts the person in the history of the records an erasure erased or
 * deleted (ADR 0062), in the unit of work of the erasure, after the modules
 * changed them, so the entries the erasure itself wrote are redacted too.
 *
 * The history of a record about the person, and of what is rooted on it,
 * loses every value the record's mapping declares identifying or a file;
 * the history of a record that only mentions the person, or that is work the
 * person did for the firm, loses the person's names and e-mail addresses.
 * Every value of every redacted entry loses those. The history of a retained
 * or kept record stays whole, until its retention ends.
 */
interface HistoryRedaction
{
    /**
     * @param array<string, bool> $records  the ids of the records erased or deleted: true when the record is about the person, false when it only mentions them
     * @param list<string>        $retained the ids of the records retained or kept, whose history stays whole
     *
     * @return list<RedactedEntry>
     */
    public function redact(DataSubject $subject, array $records, array $retained): array;
}
