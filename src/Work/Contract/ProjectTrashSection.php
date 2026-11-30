<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Work\Contract;

/**
 * A section of a project's trash: a titled table, each row with its restore
 * action, posted with a CSRF token of the id given. It is a list with views when
 * the section gives its table as one (since module API 3.7), else a plain table
 * of its columns and rows.
 */
final readonly class ProjectTrashSection
{
    /**
     * @param string                     $key     lowercase letters, digits and dashes, unique on the page; of a list with views also its list slot, so without dashes
     * @param list<array<string, mixed>> $columns as Ui:DataTable takes them
     * @param list<array<string, mixed>> $rows    as Ui:DataTable takes them
     * @param string                     $tokenId the id of the CSRF token the row actions post
     * @param array<string, mixed>|null  $table   the list with views, as _list_table.html.twig takes it, its state under the list slot named as the key
     */
    public function __construct(
        public string $key,
        public string $title,
        public array $columns,
        public array $rows,
        public string $tokenId,
        public int $weight = 0,
        public ?array $table = null,
    ) {
    }
}
