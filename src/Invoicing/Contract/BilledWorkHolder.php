<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Invoicing\Contract;

use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;

/**
 * Says whether an invoice bills work of the module (since module API 3.14), so
 * that the API refuses to replace its lines: a line sent over the API names no
 * stored line, and the work would move to whatever line lands at its place. A
 * module implements this and is tagged automatically.
 */
#[AutoconfigureTag(self::TAG)]
interface BilledWorkHolder
{
    public const string TAG = 'foresi.invoicing.billed_work_holder';

    /**
     * Whether any line of the invoice bills work of the module now.
     */
    public function bills(string $invoiceId): bool;
}
