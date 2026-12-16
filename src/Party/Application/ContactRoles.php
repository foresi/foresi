<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Party\Application;

use Foresi\Party\Contract\PartyRef;
use Foresi\Party\Contract\PartyRoles;
use Foresi\Party\Domain\Party;
use Foresi\Party\Domain\PartyRole;

/**
 * Doctrine resolves PartyRef to Party, so a contact another module's record points
 * to is the entity itself.
 */
final readonly class ContactRoles implements PartyRoles
{
    public function markCustomer(PartyRef $party): void
    {
        $this->add($party, PartyRole::Customer);
    }

    public function markSupplier(PartyRef $party): void
    {
        $this->add($party, PartyRole::Supplier);
    }

    private function add(PartyRef $party, PartyRole $role): void
    {
        if (!$party instanceof Party) {
            throw new \LogicException(\sprintf('A contact is a %s, not a %s.', Party::class, $party::class));
        }
        $party->addRole($role);
    }
}
