<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Tests\Shared\Fixtures\Privacy;

use Doctrine\ORM\Mapping as ORM;
use Foresi\Shared\Contract\Privacy\PersonalData;

/**
 * Test-only embeddable that embeds an address and declares its e-mail address,
 * as the party on a document does.
 */
#[ORM\Embeddable]
class FixtureContactCard
{
    public function __construct(
        #[ORM\Column(type: 'string', nullable: true)]
        #[PersonalData]
        private ?string $email = null,
        #[ORM\Embedded(class: FixtureAddress::class)]
        private FixtureAddress $address = new FixtureAddress(),
    ) {
    }

    public function email(): ?string
    {
        return $this->email;
    }

    public function address(): FixtureAddress
    {
        return $this->address;
    }
}
