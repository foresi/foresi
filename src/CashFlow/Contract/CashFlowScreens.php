<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\CashFlow\Contract;

/**
 * The names of the screens of the cash flow that code without screens links to (since module API 3.19). Their routes exist only with Ui installed: build the address with Shared's ScreenUrls.
 */
final class CashFlowScreens
{
    /** The planned items of a direction, by FlowDirection's value. */
    public const array PLANNED = ['in' => 'app_cash_flow_planned_income', 'out' => 'app_cash_flow_planned_costs'];

    /** The page of one planned item of the direction, with the parameter "id". */
    public static function plannedItem(FlowDirection $direction): string
    {
        return self::PLANNED[$direction->value].'_item';
    }

    private function __construct()
    {
    }
}
