<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Ui\Contract;

/**
 * The columns of the lists, as the modules register them (DataSource): what a list
 * shows and how it sorts. A screen of a module reads them through this port; Ui keeps
 * the registry.
 *
 * Since module API 4.0.
 */
interface ListColumns
{
    /**
     * A sort of the list, such as "-due_date": by a column the list's query sorts by, named by its
     * key or an alias (today's ?sort=dueDate), a minus for descending. Anything else gives the
     * fallback.
     */
    public function sort(string $list, string $sort, string $fallback): string;

    /**
     * @param array<string, mixed>         $context what the list's module knows of the screen, such as several firms or the trash
     * @param array<array-key, mixed>|null $display a view's display payload; null keeps the registry's defaults
     */
    public function display(string $list, array $context = [], ?array $display = null): ListDisplay;
}
