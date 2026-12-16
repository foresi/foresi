<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Contacts\Application;

use Foresi\Shared\Contract\RefusalKind;
use Foresi\Shared\Contract\Refused;

/**
 * The contact is restricted on the person's erasure request while the law
 * keeps records that name it (GDPR Art. 18): it is not restored. Nothing was
 * written.
 */
final class ContactRestricted extends \DomainException implements Refused
{
    public function __construct(private readonly string $partyId)
    {
        parent::__construct('The contact is restricted on the person\'s erasure request until the law no longer keeps their records; it cannot be restored.');
    }

    public function reason(): string
    {
        return 'contact_restricted';
    }

    public function kind(): RefusalKind
    {
        return RefusalKind::Conflict;
    }

    public function field(): ?string
    {
        return null;
    }

    public function details(): array
    {
        return ['party_id' => $this->partyId];
    }
}
