<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Party\Application;

use Foresi\Party\Contract\VatPeriodLength;
use Foresi\Party\Domain\Address;
use Foresi\Party\Domain\RegistrationNumber;
use Foresi\Party\Domain\VatId;
use Foresi\Party\Domain\VatStatus;

/**
 * The checked values of the firm, from its settings page or the API (FirmRules).
 */
final readonly class LegalEntityInput
{
    public function __construct(
        public string $name,
        public RegistrationNumber $registrationNumber,
        public ?VatId $vatId,
        public Address $address,
        public VatStatus $vatStatus,
        public string $registerEntry,
        // The first day of the VAT status, set on the first-run setup only; null: from the start.
        public ?\DateTimeImmutable $vatValidFrom = null,
        // The length of a registered payer's VAT periods, set on the first-run setup only; null: a month.
        public ?VatPeriodLength $vatPeriodLength = null,
    ) {
    }
}
