<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\CashFlow\Contract;

/**
 * How sure an expected flow is: a document that exists, work done and not
 * invoiced yet (since module API 3.19), an occurrence of a schedule such as a
 * recurring invoice, a won deal that is not invoiced yet (since module API
 * 1.8), a project budget approved and not worked yet (since module API 4.8),
 * a plan someone entered, or an estimate a source computed.
 */
enum FlowCertainty: string
{
    case Document = 'document';
    /** Billable time logged and not invoiced yet: work done and owed, its invoice not issued (ADR 0057). */
    case Work = 'work';
    case Schedule = 'schedule';
    /** A won deal's planned invoice, not issued yet: agreed with the client, its day still a plan. */
    case Deal = 'deal';
    /** The hours left of a project's budget, approved and not logged yet, at the project's rate (ADR 0067). */
    case Budget = 'budget';
    case Plan = 'plan';
    case Estimate = 'estimate';

    /**
     * @return list<string>
     */
    public static function values(): array
    {
        return array_map(static fn (self $certainty): string => $certainty->value, self::cases());
    }
}
