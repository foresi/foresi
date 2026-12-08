<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Tests\Party\Infrastructure\Support;

use Foresi\Shared\Application\ActorRole;

/**
 * A staff member whose ownership a test turns on and off, as the container
 * keeps the first role it was given.
 */
final class SwitchableRole implements ActorRole
{
    public function __construct(public bool $owner)
    {
    }

    public function userId(): string
    {
        return '0192f1a4-0000-7000-8000-0000000000a0';
    }

    public function isOwner(): bool
    {
        return $this->owner;
    }

    public function isStaff(): bool
    {
        return true;
    }

    public function isStaffMember(string $userId): bool
    {
        return true;
    }
}
