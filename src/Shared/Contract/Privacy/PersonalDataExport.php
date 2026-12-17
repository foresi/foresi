<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Shared\Contract\Privacy;

/**
 * The export of a data subject's data (ADR 0058) that a module writes its
 * records and files into. Foresi gives it to PersonalDataSource::export().
 *
 * @since module API 3.21
 */
interface PersonalDataExport
{
    /**
     * Adds a record: its values by name, as the module's API names them, with
     * dates as ISO 8601 strings and nested values as arrays.
     *
     * @param array<string, mixed> $values
     */
    public function record(string $record, string $id, array $values): void;

    /**
     * Adds a file of a record, read from a readable local path, under the
     * name the person sees.
     */
    public function file(string $record, string $id, string $name, string $path): void;
}
