<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Import\Contract;

/**
 * Reads the text of a cell as the value of a target's field (since module API 4.0),
 * as the import of a file reads it with the default options: dates day first, a
 * decimal comma or point.
 */
interface FieldNormaliser
{
    /**
     * @return mixed null for an empty cell; a string, int, bool, \DateTimeImmutable or list of e-mail addresses for the field type; a RowError for text that cannot be read
     */
    public function normalise(FieldDefinition $field, string $raw): mixed;
}
