<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Party\Contract;

/**
 * Marks what a contact is to the firm when another module's record makes it so,
 * such as a customer once an invoice is issued to it (since module API 4.0). In the
 * caller's unit of work; the other roles stay.
 */
interface PartyRoles
{
    public function markCustomer(PartyRef $party): void;

    public function markSupplier(PartyRef $party): void;
}
