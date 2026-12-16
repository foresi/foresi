<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Tests\Shared\Fixtures\Privacy;

use Doctrine\ORM\Mapping as ORM;
use Foresi\Shared\Contract\Privacy\PersonalData;
use Foresi\Shared\Contract\Privacy\PersonalDataKind;
use Foresi\Shared\Domain\Id;

/**
 * Test-only entity with the declarations of personal data the tests of Shared
 * read, mapped in the test environment only, so they need no other module.
 */
#[ORM\Entity]
#[ORM\Table(name: 'test_privacy_person')]
class FixturePerson
{
    #[ORM\Id]
    #[ORM\Column(type: 'guid')]
    private string $id;

    public function __construct(
        #[ORM\Column(type: 'string')]
        #[PersonalData]
        private string $name,
        #[ORM\Column(type: 'text', nullable: true)]
        #[PersonalData(PersonalDataKind::FreeText)]
        private ?string $note = null,
        #[ORM\Column(type: 'string', nullable: true)]
        private ?string $code = null,
        #[ORM\Embedded(class: FixtureContactCard::class)]
        private FixtureContactCard $card = new FixtureContactCard(),
        #[ORM\Embedded(class: FixtureCode::class)]
        #[PersonalData(PersonalDataKind::File)]
        private FixtureCode $stamp = new FixtureCode(),
        #[ORM\Embedded(class: FixtureCode::class)]
        #[PersonalData]
        private FixtureCode $registrationNumber = new FixtureCode(),
    ) {
        $this->id = Id::generate();
    }

    public function id(): string
    {
        return $this->id;
    }

    /**
     * @return array{string, ?string, ?string, FixtureContactCard, FixtureCode, FixtureCode}
     */
    public function values(): array
    {
        return [$this->name, $this->note, $this->code, $this->card, $this->stamp, $this->registrationNumber];
    }
}
