<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\TaxesAndContributions\Infrastructure\Column;

/**
 * A row of the expense methods compared: one figure of each method, by the method's value.
 */
final readonly class ComparisonRow
{
    /**
     * @param array<string, TaxFigure> $methods
     */
    public function __construct(public string $key, public string $label, public ?string $kind, public array $methods)
    {
    }
}
