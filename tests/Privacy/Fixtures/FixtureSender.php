<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Tests\Privacy\Fixtures;

use Doctrine\ORM\Mapping as ORM;

/**
 * Who sent a letter: an embeddable whose columns the letter declares at once.
 */
#[ORM\Embeddable]
class FixtureSender
{
    public function __construct(
        #[ORM\Column(name: 'display_name', type: 'string', length: 120)]
        public string $displayName,
        #[ORM\Embedded(class: FixtureAddress::class, columnPrefix: 'address_')]
        public FixtureAddress $address,
    ) {
    }
}
