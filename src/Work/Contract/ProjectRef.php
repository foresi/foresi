<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Work\Contract;

use Foresi\Party\Contract\PartyRef;

/**
 * A project as another module's record points to it, such as the project of a time
 * entry (since module API 4.0). Map the association to this interface; Work resolves
 * it to its entity.
 */
interface ProjectRef
{
    public function id(): string;

    public function name(): string;

    public function isArchived(): bool;

    /** The contact the work is for; null for internal work. */
    public function client(): ?PartyRef;
}
