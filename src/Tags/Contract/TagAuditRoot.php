<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Tags\Contract;

/**
 * The audited entity whose history shows the tags of a record (since module API
 * 3.18): its class, as the history is read by, and its id.
 */
final readonly class TagAuditRoot
{
    /**
     * @param class-string $class
     */
    public function __construct(public string $class, public string $id)
    {
    }
}
