<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Import\Contract;

/**
 * The import targets of the installed modules, by key (since module API 4.0), for a
 * module that imports into another's records from its own source, such as an
 * importer of an outside system that writes contacts through Contacts' target.
 */
interface ImportTargets
{
    /**
     * @throws \InvalidArgumentException for a key of no installed target
     */
    public function get(string $key): ImportTarget;
}
