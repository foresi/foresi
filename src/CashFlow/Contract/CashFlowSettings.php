<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\CashFlow\Contract;

/**
 * The forecast settings of the firm that its sources read. Since module API 4.5.
 */
interface CashFlowSettings
{
    /**
     * When unbilled time is assumed to be invoiced if its project gives no day; none when never set.
     */
    public function unbilledTimeDefault(): UnbilledTimeDefault;
}
