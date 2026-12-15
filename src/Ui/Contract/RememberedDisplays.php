<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Ui\Contract;

use Foresi\Shared\Application\View\ListDefinition;
use Foresi\Shared\Application\View\ListView;

/**
 * The display of a list as the person left it: the working display of the address, or
 * else the one remembered for the person and the view, or else the view's own.
 *
 * Since module API 4.0.
 */
interface RememberedDisplays
{
    /**
     * @param string                  $columns  the list's key in the column registry
     * @param array<string, mixed>    $context  the list's context, as ListColumns::display() takes it
     * @param string                  $list     the list's key among the saved views' lists
     * @param array<array-key, mixed> $query    the list's query
     * @param list<string>            $groups   what the list can group by, its default first (WorkingDisplay::read())
     * @param ListDefinition|null     $filters  the list's filter fields, whose quick filters the view pins; null for a list without
     * @param bool                    $calendar whether the list can be laid out as a calendar (WorkingDisplay::read())
     */
    public function read(string $columns, array $context, string $list, ListView $view, array $query, array $groups = [], ?ListDefinition $filters = null, bool $calendar = false): WorkingState;
}
