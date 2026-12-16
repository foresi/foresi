<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Tests\Shared\Fixtures\Privacy;

use Doctrine\ORM\Mapping as ORM;

/**
 * Test-only embeddable with one undeclared column, which takes the declaration
 * of the property that embeds it.
 */
#[ORM\Embeddable]
class FixtureCode
{
    public function __construct(
        #[ORM\Column(type: 'string', nullable: true)]
        private ?string $value = null,
    ) {
    }

    public function value(): ?string
    {
        return $this->value;
    }
}
