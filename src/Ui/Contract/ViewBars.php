<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Ui\Contract;

use Foresi\Shared\Application\View\ListDefinition;
use Foresi\Shared\Application\View\ListSlot;
use Foresi\Shared\Application\View\ListView;
use Foresi\Shared\Application\View\ViewFilter;

/**
 * The bar of saved views above a list and the sheet to manage them, as a screen renders them.
 *
 * Since module API 4.0.
 */
interface ViewBars
{
    /**
     * @param list<ListView>        $views       the list's views, as ListViews::of() gives them
     * @param string                $sort        the sort the list shows, as in its address
     * @param string                $defaultSort the list's own order, which a view without a sort shows
     * @param array<string, string> $keep        what Reset keeps of the address: the search
     * @param ListSlot|null         $slot        where the list keeps its state on a page of several tables; null for the page's one
     * @param array<string, string> $parameters  the route's own parameters, such as the record a detail page shows
     *
     * @return array{viewBar: array{modified: bool, canSave: bool, resetHref: string, list: string, ref: string, filter: string, sort: string, display: string, displayChanged: bool, return: string, base: string}, manageViews: array<string, mixed>}
     */
    public function of(ListDefinition $list, array $views, ListView $view, ViewFilter $working, string $sort, string $defaultSort, WorkingState $display, string $route, array $keep, ?ListSlot $slot = null, array $parameters = []): array;
}
