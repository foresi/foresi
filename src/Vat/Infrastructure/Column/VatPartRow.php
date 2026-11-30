<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Vat\Infrastructure\Column;

/**
 * One part of a VAT period; its amounts are null while the module does not count it, which empty says.
 */
final readonly class VatPartRow
{
    public function __construct(public string $key, public string $label, public ?string $output, public ?string $input, public string $empty)
    {
    }
}
