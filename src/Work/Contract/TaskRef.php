<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Work\Contract;

/**
 * A task as another module's record points to it, such as the task of a time entry
 * (since module API 4.0). Map the association to this interface; Work resolves it to
 * its entity.
 */
interface TaskRef
{
    public function id(): string;

    public function title(): string;

    public function project(): ProjectRef;

    /** The minutes the task is estimated at, or null for no estimate. */
    public function estimateMinutes(): ?int;

    /** Whether the task is in the trash. */
    public function isDeleted(): bool;
}
