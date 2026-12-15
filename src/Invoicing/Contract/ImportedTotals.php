<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Invoicing\Contract;

/**
 * What a document comes to, in minor units of the home currency: net, VAT, gross
 * before the rounding of the total, and what is payable after it.
 *
 * Since module API 4.0.
 */
final readonly class ImportedTotals
{
    public function __construct(public int $net, public int $vat, public int $gross, public int $payable)
    {
    }

    public function equals(self $other): bool
    {
        return $this->net === $other->net && $this->vat === $other->vat && $this->gross === $other->gross && $this->payable === $other->payable;
    }
}
