<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Tests\Privacy\Fixtures;

use Doctrine\ORM\Mapping as ORM;
use Foresi\Shared\Contract\Privacy\NotPersonalData;

/**
 * An address inside the sender of a letter: an embeddable in an embeddable.
 */
#[ORM\Embeddable]
class FixtureAddress
{
    public function __construct(
        #[ORM\Column(type: 'string', length: 120)]
        public string $street,
        #[ORM\Column(name: 'country_code', type: 'string', length: 2)]
        #[NotPersonalData]
        public string $countryCode,
    ) {
    }
}
