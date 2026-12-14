<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Work\Domain;

use Doctrine\ORM\Mapping as ORM;

/**
 * A label on a task as Work kept it before it became a tag of the task with the
 * same id (spec 36.18). Nothing reads or writes it any more, and it no longer
 * holds a task back from being deleted for good: the table stays one release,
 * mapped so that the schema knows it, and the release after drops it.
 */
#[ORM\Entity]
#[ORM\Table(name: 'task_label')]
#[ORM\Index(name: 'idx_c9034bc88db60186', columns: ['task_id'])]
#[ORM\Index(name: 'idx_task_label_label', columns: ['label_id'])]
#[ORM\UniqueConstraint(name: 'uniq_task_label', columns: ['task_id', 'label_id'])]
final readonly class RetiredTaskLabel
{
    private function __construct(
        #[ORM\Id]
        #[ORM\Column(type: 'guid')]
        public string $id,
        #[ORM\Column(name: 'task_id', type: 'guid')]
        public string $taskId,
        #[ORM\ManyToOne(targetEntity: RetiredLabel::class)]
        #[ORM\JoinColumn(name: 'label_id', referencedColumnName: 'id', nullable: false, onDelete: 'RESTRICT')]
        public RetiredLabel $label,
    ) {
    }
}
