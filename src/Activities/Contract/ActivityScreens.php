<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Activities\Contract;

/**
 * The names of the screens of activities that code without screens and other modules link to (since module API 3.19). Their routes exist only with Ui installed: build the address with Shared's ScreenUrls.
 */
final class ActivityScreens
{
    /** The page of one activity, with the parameter "id". */
    public const string ACTIVITY = 'app_activity';

    private function __construct()
    {
    }
}
