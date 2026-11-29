<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Invoicing\Infrastructure\Column;

/**
 * A line of an issued document or of a recurring invoice as a row of its detail, as the detail
 * words it: the text, the quantity with its unit, the price, the VAT rate and the total, and what
 * other modules add to it (InvoicingSlots): badges after its text, a problem said under it and
 * entries of its row menu.
 */
final readonly class LineRow
{
    /**
     * @param list<array{label: string, tone: string}>               $badges
     * @param list<array{label: string, href: string, dialog: bool}> $actions
     */
    public function __construct(
        public string $id,
        public string $text,
        public string $quantity,
        public string $price,
        public string $rate,
        public string $total,
        public array $badges = [],
        public ?string $alert = null,
        public array $actions = [],
    ) {
    }
}
