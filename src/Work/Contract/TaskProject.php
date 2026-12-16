<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Work\Contract;

/**
 * A project a new task of the person can go in (TaskIntake::projects).
 *
 * Since module API 4.0.
 */
final readonly class TaskProject
{
    /**
     * @param bool $organisationOnly seen only by the people of the organisation, so a task of it may be private
     */
    public function __construct(public string $id, public string $name, public bool $organisationOnly)
    {
    }
}
