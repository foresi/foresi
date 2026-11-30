<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Contacts\Infrastructure\Column;

/**
 * A bank account as a row of its contact's tab: its id, the IBAN in groups of four, the BIC,
 * its label and whether it is the primary one.
 */
final readonly class PartyBankAccountRow
{
    public function __construct(
        public string $id,
        public string $iban,
        public string $bic,
        public string $label,
        public bool $primary,
    ) {
    }
}
