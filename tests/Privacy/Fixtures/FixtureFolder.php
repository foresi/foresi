<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Tests\Privacy\Fixtures;

use Doctrine\ORM\Mapping as ORM;
use Foresi\Shared\Contract\Privacy\NotPersonalData;
use Foresi\Shared\Domain\Id;

/**
 * A folder a letter of the tests is filed in: a reference RecordValues gives by its id.
 */
#[ORM\Entity]
#[ORM\Table(name: 'test_privacy_fixture_folder')]
class FixtureFolder
{
    #[ORM\Id]
    #[ORM\Column(type: 'guid')]
    public string $id;

    public function __construct(
        #[ORM\Column(type: 'string', length: 60)]
        #[NotPersonalData]
        public string $name,
    ) {
        $this->id = Id::generate();
    }
}
