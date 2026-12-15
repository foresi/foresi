<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Ui\Contract\Field;

use Symfony\Component\HttpFoundation\Request;

/**
 * The custom fields of a record in a form of a screen: what the inputs start with, and
 * what a posted form holds.
 *
 * Since module API 4.0.
 */
interface CustomFieldForms
{
    /**
     * What the inputs of a record's fields start with: its values, or none for a new record.
     *
     * @return array<string, string|list<string>> by field key, a reference's name under "<key>__text"
     */
    public function values(string $record, ?string $id): array;

    /**
     * What the inputs start with for values kept outside a record, as the API writes
     * them, such as the fields a recurring task gives each of its tasks.
     *
     * @param array<string, mixed> $stored by field key, a date as YYYY-MM-DD, a date-time in ISO 8601 and an amount as {amount_minor, currency, minor_units}
     *
     * @return array<string, string|list<string>> by field key, a reference's name under "<key>__text"
     */
    public function valuesFrom(string $record, array $stored): array;

    /**
     * The fields of a posted form, parsed.
     *
     * @param bool        $creating     whether the record is new, so a required field needs a value
     * @param bool        $requiredOnly whether the form shows only the required fields, as a short dialog does
     * @param string|null $key          the one field the form holds, such as a field of a task's sidebar
     */
    public function read(string $record, Request $request, bool $creating, bool $requiredOnly = false, ?string $key = null): CustomFieldSubmission;
}
