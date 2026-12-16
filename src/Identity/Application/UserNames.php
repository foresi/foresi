<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Identity\Application;

use Foresi\Identity\Contract\MembershipRef;
use Foresi\Identity\Domain\User;

/**
 * The name every module shows for a person of the firm: their display name,
 * or "Former user" once their account is erased (ADR 0058, D7), never the
 * erased value.
 */
interface UserNames
{
    public function of(User|MembershipRef $person): string;

    /**
     * What stands for an erased user's name.
     */
    public function formerUser(): string;
}
