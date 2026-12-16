<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Catalog\Contract;

/**
 * The names of the screens of the catalogue that code without screens and other modules link to (since module API 4.0). Their routes exist only with Ui installed: build the address with Shared's ScreenUrls.
 */
final class CatalogScreens
{
    /** The page of one product, with the parameter "id". */
    public const string PRODUCT = 'app_catalog_product';

    private function __construct()
    {
    }
}
