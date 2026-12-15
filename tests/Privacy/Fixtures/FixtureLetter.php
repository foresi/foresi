<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Tests\Privacy\Fixtures;

use Doctrine\ORM\Mapping as ORM;
use Foresi\Audit\Domain\Audited;
use Foresi\Audit\Domain\AuditExcluded;
use Foresi\Shared\Contract\Privacy\NotPersonalData;
use Foresi\Shared\Contract\Privacy\PersonalData;
use Foresi\Shared\Contract\Privacy\PersonalDataKind;
use Foresi\Shared\Domain\Id;

/**
 * A letter of the tests about a contact or a user: with an embedded sender
 * whose address is embedded in turn, a folder it references, a secret the
 * audit log leaves out and a copy it leaves out but that is personal data.
 */
#[ORM\Entity]
#[ORM\Table(name: 'test_privacy_fixture_letter')]
class FixtureLetter implements Audited
{
    #[ORM\Id]
    #[ORM\Column(type: 'guid')]
    public string $id;

    #[ORM\ManyToOne(targetEntity: FixtureFolder::class)]
    #[ORM\JoinColumn(name: 'folder_id', nullable: true)]
    public ?FixtureFolder $folder = null;

    #[AuditExcluded]
    #[ORM\Column(name: 'secret_hash', type: 'string', length: 64, nullable: true)]
    #[NotPersonalData]
    public ?string $secretHash = null;

    /** The path of a copy of the letter, a file. */
    #[AuditExcluded]
    #[ORM\Column(name: 'copy_path', type: 'string', length: 255, nullable: true)]
    #[PersonalData(PersonalDataKind::File)]
    public ?string $copyPath = null;

    public function __construct(
        #[ORM\Column(name: 'party_id', type: 'guid', nullable: true)]
        public ?string $partyId,
        #[ORM\Column(name: 'user_id', type: 'guid', nullable: true)]
        public ?string $userId,
        #[ORM\Column(type: 'text')]
        #[PersonalData(PersonalDataKind::FreeText)]
        public string $body,
        #[ORM\Embedded(class: FixtureSender::class, columnPrefix: 'sender_')]
        #[PersonalData]
        public FixtureSender $sender,
        #[ORM\Column(name: 'sent_on', type: 'date_immutable', nullable: true)]
        public ?\DateTimeImmutable $sentOn = null,
        #[ORM\Column(type: 'string', length: 16, enumType: FixtureLetterState::class)]
        #[NotPersonalData]
        public FixtureLetterState $state = FixtureLetterState::Draft,
    ) {
        $this->id = Id::generate();
    }
}
