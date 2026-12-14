<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Tags\Domain;

use Doctrine\ORM\Mapping as ORM;
use Foresi\Audit\Domain\Audited;
use Foresi\Audit\Domain\AuditRooted;
use Foresi\Audit\Domain\AuditRootRef;
use Foresi\Shared\Domain\Id;

/**
 * A tag on a record of some kind, such as a task. The record is another
 * module's, named by its kind and id, without a foreign key to its table.
 *
 * A link is audited under its record when the record's module names the root
 * (TagTarget::auditRoot), so "tag added" and "tag removed" show in the record's
 * history; the root is given before the link is stored or removed, and is not
 * stored itself. Without one the link is its own root.
 */
#[ORM\Entity]
#[ORM\Table(name: 'tags_link')]
#[ORM\UniqueConstraint(name: 'uniq_tags_link', columns: ['tag_id', 'kind', 'record_id'])]
#[ORM\Index(name: 'idx_tags_link_record', columns: ['kind', 'record_id'])]
class TagLink implements Audited, AuditRooted
{
    public const int MAX_KIND = 64;

    #[ORM\Id]
    #[ORM\Column(type: 'guid')]
    private string $id;

    private ?AuditRootRef $root = null;

    public function __construct(
        #[ORM\ManyToOne(targetEntity: Tag::class)]
        #[ORM\JoinColumn(name: 'tag_id', nullable: false, onDelete: 'RESTRICT')]
        private readonly Tag $tag,
        #[ORM\Column(type: 'string', length: self::MAX_KIND)]
        private readonly string $kind,
        #[ORM\Column(name: 'record_id', type: 'guid')]
        private readonly string $recordId,
        #[ORM\Column(name: 'created_at', type: 'datetime_immutable')]
        private readonly \DateTimeImmutable $createdAt,
        #[ORM\Column(name: 'created_by', type: 'guid', nullable: true)]
        private readonly ?string $createdBy,
    ) {
        $this->id = Id::generate();
    }

    /**
     * Whose history the link's creation or removal goes to; null keeps it its own.
     */
    public function rootedAt(?AuditRootRef $root): void
    {
        $this->root = $root;
    }

    public function auditRoot(): object
    {
        return $this->root ?? $this;
    }

    public function id(): string
    {
        return $this->id;
    }

    public function tag(): Tag
    {
        return $this->tag;
    }

    public function kind(): string
    {
        return $this->kind;
    }

    public function recordId(): string
    {
        return $this->recordId;
    }

    public function createdAt(): \DateTimeImmutable
    {
        return $this->createdAt;
    }

    public function createdBy(): ?string
    {
        return $this->createdBy;
    }
}
