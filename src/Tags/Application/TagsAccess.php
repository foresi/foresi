<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Tags\Application;

use Foresi\Audit\Application\AuditActor;
use Foresi\Identity\Contract\StaffCheck;

/**
 * Who manages the tags: the owners and members of the firm (spec 36.18, D2).
 * A guest only ticks tags on a record its module lets them change.
 */
final readonly class TagsAccess
{
    public function __construct(private StaffCheck $staff, private AuditActor $actor)
    {
    }

    public function isStaff(): bool
    {
        return $this->staff->isStaff();
    }

    /**
     * @throws TagsRefused forbidden
     */
    public function assertStaff(): void
    {
        if (!$this->staff->isStaff()) {
            throw TagsRefused::forbidden();
        }
    }

    public function userId(): ?string
    {
        return $this->actor->userId();
    }
}
