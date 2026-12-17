<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Shared\Contract\Privacy;

use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;

/**
 * The personal data a module keeps about people (ADR 0058): one per module
 * that stores data about natural persons, in its Integration/Privacy/
 * directory. Foresi asks every source when it answers a person's request for
 * access, portability or erasure.
 *
 * The values a module declares with PersonalData decide the default; a source
 * adds what only the module knows: how its records link to a person, its
 * files, and what the law makes it keep.
 *
 * @since module API 3.21
 */
#[AutoconfigureTag(self::TAG)]
interface PersonalDataSource
{
    public const string TAG = 'foresi.privacy.source';

    /**
     * The module's records about the subject, each with why it was found:
     * linked by a contact or user id, or holding an e-mail address.
     */
    public function find(DataSubject $subject): FoundRecords;

    /**
     * Writes the found records to the export: their values and their files.
     */
    public function export(DataSubject $subject, FoundRecords $found, PersonalDataExport $export): void;

    /**
     * Erases the found records, each as the module decides: its personal data
     * replaced, the record deleted, or the record kept unchanged on a legal
     * basis until a day. It runs in the unit of work of the whole erasure
     * (ADR 0048): a failure of one module leaves every record as it was.
     * A found record that is no longer there is reported deleted: an erasure
     * applied again after a restore (ADR 0064) passes the records found then.
     */
    public function erase(DataSubject $subject, FoundRecords $found, ErasureContext $context): ErasureOutcome;
}
