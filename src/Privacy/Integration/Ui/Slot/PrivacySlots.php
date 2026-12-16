<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Privacy\Integration\Ui\Slot;

use Foresi\Ui\Contract\Slot\SlotItem;
use Foresi\Ui\Contract\Slot\SlotProvider;
use Foresi\Ui\Contract\Slot\Slots;

/**
 * What Privacy adds to the shell: the person's own data in the account menu, for staff and guests.
 */
final readonly class PrivacySlots implements SlotProvider
{
    public function items(string $slot, array $context): iterable
    {
        return Slots::USER_MENU === $slot ? [new SlotItem('@Privacy/_user_menu.html.twig', weight: 40)] : [];
    }
}
