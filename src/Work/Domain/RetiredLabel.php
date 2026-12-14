<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Work\Domain;

use Doctrine\ORM\Mapping as ORM;
use Foresi\Shared\Contract\Privacy\NotPersonalData;

/**
 * A label of tasks as Work kept it before the labels became tags of the Tags
 * module with the same ids (spec 36.18). Nothing reads or writes it any more:
 * the table stays one release, mapped so that the schema knows it, and the
 * release after drops it with this class.
 */
#[ORM\Entity]
#[ORM\Table(name: 'label')]
#[ORM\Index(name: 'idx_label_deleted', columns: ['deleted_at'])]
#[ORM\UniqueConstraint(name: 'uniq_label_live_name', columns: ['live_name'])]
final readonly class RetiredLabel
{
    private function __construct(
        #[ORM\Id]
        #[ORM\Column(type: 'guid')]
        public string $id,
        #[ORM\Column(length: 60)]
        #[NotPersonalData]
        public string $name,
        #[ORM\Column(length: 16)]
        #[NotPersonalData]
        public string $colour,
        #[ORM\Column(name: 'live_name', length: 60, nullable: true)]
        #[NotPersonalData]
        public ?string $liveName,
        #[ORM\Column(name: 'deleted_at', nullable: true)]
        public ?\DateTimeImmutable $deletedAt,
        #[ORM\Column(name: 'deleted_by', type: 'guid', nullable: true)]
        public ?string $deletedBy,
    ) {
    }
}
