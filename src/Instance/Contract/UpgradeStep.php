<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Instance\Contract;

/**
 * Work of a module that app:upgrade does once the database is migrated,
 * such as applying again what a restored database lacks. app:upgrade runs
 * after every deploy and after a restore, so a step does nothing when there
 * is nothing to do, and running it twice changes nothing more. A step that
 * throws fails the upgrade, which the operator runs again once it is fixed.
 * Implementations are tagged TAG by autoconfiguration.
 */
interface UpgradeStep
{
    public const string TAG = 'foresi.instance.upgrade_step';

    /**
     * A stable name, at most 64 characters, starting with the module id.
     */
    public function name(): string;

    /**
     * Does the work.
     *
     * @return string|null one sentence on what it did, for the operator; null when there was nothing to do
     */
    public function run(): ?string;
}
