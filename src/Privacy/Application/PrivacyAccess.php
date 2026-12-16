<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Privacy\Application;

use Foresi\Audit\Application\AuditActor;
use Foresi\Identity\Application\OwnerCheck;

/**
 * Who handles the requests of people about their data: the owners of the firm
 * (ADR 0058), on the screens, over REST and MCP alike.
 */
final readonly class PrivacyAccess
{
    public function __construct(private OwnerCheck $owner, private AuditActor $actor)
    {
    }

    public function isOwner(): bool
    {
        return $this->owner->isOwner();
    }

    /**
     * @throws PrivacyRefused forbidden
     */
    public function assertOwner(): void
    {
        if (!$this->owner->isOwner()) {
            throw PrivacyRefused::forbidden();
        }
    }

    public function userId(): ?string
    {
        return $this->actor->userId();
    }
}
