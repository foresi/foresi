<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Contacts\Infrastructure\Column;

/**
 * A contact person as a row of its contact's tab: the link's id, the other party it links to
 * (the person of a company, or the company a person is a contact of), its name, the position and
 * whether it is the primary one.
 */
final readonly class ContactPersonRow
{
    public function __construct(
        public string $id,
        public string $otherId,
        public string $name,
        public string $position,
        public bool $primary,
    ) {
    }
}
