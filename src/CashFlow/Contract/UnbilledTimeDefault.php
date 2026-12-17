<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\CashFlow\Contract;

/**
 * When the forecast assumes that unbilled time is invoiced if its project
 * gives no day: a setting of the firm (CashFlowSettings). Since module API 4.5.
 */
enum UnbilledTimeDefault: string
{
    /** Nobody assumes a day: the time stays undated, outside every balance. */
    case None = 'none';
    /** Invoiced on the last day of the current month. */
    case EndOfMonth = 'end_of_month';

    /**
     * The day it assumes the time is invoiced on, null for none.
     */
    public function invoiceDay(\DateTimeImmutable $today): ?\DateTimeImmutable
    {
        return match ($this) {
            self::None => null,
            self::EndOfMonth => $today->modify('last day of this month')->setTime(0, 0),
        };
    }
}
