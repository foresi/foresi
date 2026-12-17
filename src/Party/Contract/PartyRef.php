<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Party\Contract;

/**
 * A contact as another module's record points to it, such as the client of a
 * project or the customer of an invoice (since module API 4.0). Map the
 * association to this interface; Party resolves it to its entity, so the record
 * never names the entity. Read the rest of the contact through PartyDirectory.
 */
interface PartyRef
{
    public function id(): string;

    public function displayName(): string;

    /** Whether the contact is a person rather than a company. */
    public function isPerson(): bool;

    public function isArchived(): bool;
}
