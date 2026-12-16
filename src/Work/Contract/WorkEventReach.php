<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Work\Contract;

use Foresi\Shared\Contract\Event\EventSubject;

/**
 * Who reads the history of work, for a module whose events hang on projects and
 * tasks, such as time, and that answers as Work does (since module API 4.0).
 */
interface WorkEventReach
{
    /** Whether the signed-in person reads the history of work at all. */
    public function mayRead(): bool;

    /** Whether the person of the user reads the history of work at all. */
    public function mayUserRead(string $userId): bool;

    /** Whether the signed-in person sees the project or task the event is about. */
    public function sees(EventSubject $subject): bool;

    /** Whether the person of the user sees the project or task the event is about. */
    public function userSees(string $userId, EventSubject $subject): bool;
}
