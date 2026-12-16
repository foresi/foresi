<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Privacy\Contract;

use Foresi\Shared\Contract\Privacy\DataSubject;

/**
 * Erases the values an entity declares PersonalData (ADR 0058), so that a
 * module's PersonalDataSource erases its records the same way every other
 * module does. It changes the entity in memory, through its mapping; the
 * erasure stores it with the rest. A value the audit log leaves out is erased
 * too when it declares itself PersonalData.
 *
 * - Identifying: replaced whole by PersonalData::ERASED in a text column
 *   (cut to the column's length), null in another nullable column, and the
 *   empty list in a JSON column that is not nullable; another column is left
 *   as it is, for the module to decide.
 * - FreeText: the subject's names and e-mail addresses replaced in it
 *   (Mentions::replace(), in every string of a JSON column).
 * - File: left as it is; erase() gives its key, for the module to delete the
 *   file afterwards (ErasureContext::afterwards()).
 *
 * A column with a unique index keeps unique values: the module replaces such
 * a value itself, such as a user's e-mail address.
 *
 * @since module API 4.1
 */
interface PersonalValues
{
    /**
     * Erases every value of the entity declared PersonalData, as its kind says.
     *
     * @param list<string> $keep the properties to leave as they are, such as
     *                           a unique one the module replaces itself
     *
     * @return list<string> the keys of the files the entity declares, not null
     */
    public function erase(object $entity, DataSubject $subject, array $keep = []): array;

    /**
     * Replaces the subject's names and e-mail addresses in the entity's values
     * declared PersonalData(FreeText) only, for a record that merely mentions
     * the subject, such as a colleague's comment.
     *
     * @return bool whether a value changed
     */
    public function eraseMentions(object $entity, DataSubject $subject): bool;
}
