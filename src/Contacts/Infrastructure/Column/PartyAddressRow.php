<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Contacts\Infrastructure\Column;

use Foresi\Party\Domain\AddressType;

/**
 * An address as a row of its contact's tab: its id, its type and the type's label, its own
 * label and the address on one line.
 */
final readonly class PartyAddressRow
{
    public function __construct(
        public string $id,
        public AddressType $type,
        public string $typeLabel,
        public string $label,
        public string $address,
    ) {
    }
}
