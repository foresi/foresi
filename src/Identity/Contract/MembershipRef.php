<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Identity\Contract;

/**
 * A person of the organisation as another module's record points to them, such as
 * the responsible of a task or the author of a time entry (since module API 4.0).
 * Map the association to this interface; Identity resolves it to its entity.
 */
interface MembershipRef
{
    public function id(): string;

    /** The person's account, which may belong to the organisations of several firms. */
    public function userId(): string;

    /** Whether the person may still sign in to the organisation. */
    public function isActive(): bool;

    /** An owner or a team member of the organisation, not a guest of another firm. */
    public function isStaff(): bool;

    /** An owner of the organisation, who sees and may do everything in it. */
    public function isOwner(): bool;

    /** The person's name, as the organisation shows it. */
    public function displayName(): string;

    public function email(): string;

    /** The language the person reads Foresi in, such as "en". */
    public function locale(): string;
}
