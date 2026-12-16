<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Ui\Contract\Slot;

/**
 * What the providers of a screen slot put in it, for a screen that renders the slot itself.
 *
 * Since module API 4.0.
 */
interface SlotItems
{
    /**
     * @param array<string, mixed> $context
     *
     * @return list<SlotItem> by weight, then in the order the providers are registered
     */
    public function items(string $slot, array $context = []): array;
}
