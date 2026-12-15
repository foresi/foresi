<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Work\Application;

use Foresi\Identity\Contract\MembershipRef;
use Foresi\Work\Domain\NotificationPreference;

/**
 * The e-mail preferences of the people; a person with none has the defaults.
 */
interface NotificationPreferences
{
    public function of(MembershipRef $membership): ?NotificationPreference;

    /**
     * @return list<NotificationPreference>
     */
    public function all(): array;

    public function add(NotificationPreference $preference): void;
}
