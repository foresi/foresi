<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Tests\Shared\Fixtures\Privacy;

use Doctrine\ORM\Mapping as ORM;
use Foresi\Shared\Contract\Privacy\PersonalData;

/**
 * Test-only embeddable that declares its street and leaves its country code
 * undeclared, as an address does.
 */
#[ORM\Embeddable]
class FixtureAddress
{
    public function __construct(
        #[ORM\Column(type: 'string', nullable: true)]
        #[PersonalData]
        private ?string $street = null,
        #[ORM\Column(type: 'string', length: 2, nullable: true)]
        private ?string $countryCode = null,
    ) {
    }

    public function street(): ?string
    {
        return $this->street;
    }

    public function countryCode(): ?string
    {
        return $this->countryCode;
    }
}
