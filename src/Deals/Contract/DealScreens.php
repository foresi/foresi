<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Deals\Contract;

/**
 * The names of the screens of sales that code without screens and other modules link to (since module API 3.19). Their routes exist only with Ui installed: build the address with Shared's ScreenUrls.
 */
final class DealScreens
{
    /** The pipeline of deals. */
    public const string DEALS = 'app_deals';

    /** The page of one deal, with the parameter "id". */
    public const string DEAL = 'app_deal';

    private function __construct()
    {
    }
}
