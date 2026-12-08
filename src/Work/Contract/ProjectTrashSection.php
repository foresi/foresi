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
 * of its columns and rows, which is deprecated: every table of Foresi is a list
 * with views (docs/design/list-pages.md, rule 8).
 */
final readonly class ProjectTrashSection
{
    /**
     * @param string                     $key     lowercase letters, digits and dashes, unique on the page; of a list with views also its list slot, so without dashes
     * @param list<array<string, mixed>> $columns as Ui:DataTable takes them, for a section without a table; deprecated since module API 3.10, removed in 4.0, give the table instead
     * @param list<array<string, mixed>> $rows    as Ui:DataTable takes them, for a section without a table; deprecated since module API 3.10, removed in 4.0, give the table instead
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
        if (null === $table) {
            trigger_deprecation('foresi/work', '0.13', 'Creating "%s" without its table is deprecated since module API 3.10 and removed in 4.0: give the section as a list with views.', self::class);
        }
    }
}
