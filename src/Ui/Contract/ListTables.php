<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Ui\Contract;

use Foresi\Shared\Application\View\ListDefinition;
use Foresi\Shared\Application\View\ListSlot;
use Foresi\Shared\Application\View\ListTablePage;
use Foresi\Shared\Application\View\ListTables as SharedListTables;
use Foresi\Shared\Application\View\ListView;
use Foresi\Shared\Application\View\ViewFilter;

/**
 * The tables with saved views of a screen, their rows built with the display a person
 * works with: Shared's port as Ui serves it.
 *
 * @extends SharedListTables<WorkingState>
 *
 * Since module API 4.0.
 */
interface ListTables extends SharedListTables
{
    /**
     * Where the builder's Apply (spec D11) leads: the table's address with its rows read into
     * the working filter, which is left out when it is the view's own; null when the request is
     * no Apply of this table.
     *
     * @return array<array-key, mixed>|null the page's whole query
     */
    public function built(ListSlot $slot, ListDefinition $list): ?array;

    /**
     * @template T of object
     *
     * @param string                                          $columns    the list's key in the column registry
     * @param string                                          $route      the page's route
     * @param string                                          $id         the table's id among the page's, for its filter and columns sheets
     * @param list<T>|\Closure(ViewFilter, string): list<T>   $records    every record the table can show, in their order, or what reads those of a filter and a searched text of a list too long to hold, which then takes no value of a field and no searched text
     * @param \Closure(T, WorkingState): array<string, mixed> $row        a row of Ui:DataTable
     * @param (\Closure(T, string): mixed)|null               $valueOf    the value of a field of the list on a record, as RowConditions compares it
     * @param (\Closure(T): string)|null                      $searched   the text the search looks in
     * @param string|null                                     $hidden     a boolean field whose records show only while the filter names it, as a trash view does
     * @param \Closure(ViewFilter): array<string, mixed>|null $context    the columns' context of the filter shown, such as the trash
     * @param \Closure(ListView): bool|null                   $offered    which views the person gets as tabs, such as the invitations only the owner keeps
     * @param array<string, string>                           $parameters the route's own parameters, such as the record a detail page shows the table of
     */
    public function of(ListSlot $slot, ListDefinition $list, string $columns, string $route, string $id, array|\Closure $records, \Closure $row, ?\Closure $valueOf, ?\Closure $searched, string $searchLabel, ?string $hidden = null, ?\Closure $context = null, ?\Closure $offered = null, array $parameters = []): ListTablePage;
}
