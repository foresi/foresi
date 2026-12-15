<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Work\Domain;

use Doctrine\ORM\Mapping as ORM;
use Foresi\Audit\Domain\Audited;
use Foresi\Audit\Domain\AuditRooted;
use Foresi\Identity\Contract\MembershipRef;
use Foresi\Shared\Contract\Privacy\PersonalData;
use Foresi\Shared\Contract\Privacy\PersonalDataKind;
use Foresi\Shared\Domain\Id;

/**
 * What a person wrote on a task, in Markdown, audited under the task. An
 * internal comment is for the people of the organisation only; it is the
 * default, so nothing reaches a client by accident once clients read tasks.
 *
 * Deleting keeps the row, so the discussion shows that something was said
 * and removed. The text stays until the comment has been deleted for 30 days,
 * so its author or an owner may restore it; then the purge clears the text and
 * the row stays as the note that something was said. Nobody else reads the
 * text of a deleted comment. The audit log still holds what it said: the log is
 * the record of the organisation.
 */
#[ORM\Entity]
#[ORM\Table(name: 'task_comment')]
#[ORM\Index(name: 'idx_task_comment_task', columns: ['task_id', 'created_at'])]
#[ORM\Index(name: 'idx_task_comment_author', columns: ['author_id'])]
#[ORM\Index(name: 'idx_task_comment_deleted', columns: ['deleted_at'])]
class TaskComment implements Audited, AuditRooted
{
    public const int MAX_BODY_LENGTH = 20_000;

    #[ORM\Id]
    #[ORM\Column(type: 'guid')]
    private string $id;

    #[ORM\Column(type: 'text')]
    #[PersonalData(PersonalDataKind::FreeText)]
    private string $body;

    #[ORM\Column(name: 'edited_at', type: 'datetime_immutable', nullable: true)]
    private ?\DateTimeImmutable $editedAt = null;

    #[ORM\Column(name: 'deleted_at', type: 'datetime_immutable', nullable: true)]
    private ?\DateTimeImmutable $deletedAt = null;

    /** The user who deleted the comment. */
    #[ORM\Column(name: 'deleted_by', type: 'guid', nullable: true)]
    private ?string $deletedBy = null;

    /**
     * @throws \DomainException when the body is empty or too long
     */
    public function __construct(
        #[ORM\ManyToOne(targetEntity: Task::class)]
        #[ORM\JoinColumn(name: 'task_id', nullable: false, onDelete: 'RESTRICT')]
        private readonly Task $task,
        #[ORM\ManyToOne(targetEntity: MembershipRef::class)]
        #[ORM\JoinColumn(name: 'author_id', nullable: false, onDelete: 'RESTRICT')]
        private readonly MembershipRef $author,
        string $body,
        #[ORM\Column(type: 'boolean')]
        private readonly bool $internal,
        #[ORM\Column(name: 'created_at', type: 'datetime_immutable')]
        private readonly \DateTimeImmutable $createdAt,
    ) {
        $this->id = Id::generate();
        $this->body = self::checkedBody($body);
    }

    /**
     * The trimmed body a comment keeps.
     *
     * @throws \DomainException when it is empty or longer than MAX_BODY_LENGTH characters
     */
    public static function checkedBody(string $body): string
    {
        $body = trim($body);
        if ('' === $body) {
            throw new \DomainException('A comment says something.');
        }
        if (mb_strlen($body) > self::MAX_BODY_LENGTH) {
            throw new \DomainException(sprintf('A comment has at most %d characters.', self::MAX_BODY_LENGTH));
        }

        return $body;
    }

    /**
     * Saving the same text again is not an edit.
     *
     * @throws \DomainException when the comment is deleted, or the body is empty or too long
     */
    public function edit(string $body, \DateTimeImmutable $now): void
    {
        if ($this->isDeleted()) {
            throw new \DomainException('A deleted comment cannot be edited.');
        }
        $body = self::checkedBody($body);
        if ($body !== $this->body) {
            $this->body = $body;
            $this->editedAt = $now;
        }
    }

    /**
     * Keeps the text, for a restore. Deleting twice keeps the first date and who.
     */
    public function delete(string $userId, \DateTimeImmutable $now): void
    {
        if (!$this->isDeleted()) {
            $this->deletedAt = $now;
            $this->deletedBy = $userId;
        }
    }

    /**
     * Brings the text back. Restoring a comment that stands changes nothing.
     *
     * @throws \DomainException when the text is gone already
     */
    public function restore(): void
    {
        if (!$this->isDeleted()) {
            return;
        }
        if (!$this->isRestorable()) {
            throw new \DomainException('A purged comment cannot be restored.');
        }
        $this->deletedAt = null;
        $this->deletedBy = null;
    }

    /**
     * Clears the text of a deleted comment for good; the row stays in the
     * discussion. A comment that stands is left as it is.
     */
    public function purge(): void
    {
        if ($this->isDeleted()) {
            $this->body = '';
        }
    }

    public function isDeleted(): bool
    {
        return $this->deletedAt instanceof \DateTimeImmutable;
    }

    /**
     * A deleted comment whose text is still kept.
     */
    public function isRestorable(): bool
    {
        return $this->isDeleted() && '' !== $this->body;
    }

    public function id(): string
    {
        return $this->id;
    }

    public function auditRoot(): object
    {
        return $this->task;
    }

    public function task(): Task
    {
        return $this->task;
    }

    public function author(): MembershipRef
    {
        return $this->author;
    }

    /**
     * The Markdown source, kept while deleted for a restore and empty once
     * purged. Whoever shows it checks isDeleted first.
     */
    public function text(): string
    {
        return $this->body;
    }

    public function isInternal(): bool
    {
        return $this->internal;
    }

    public function createdAt(): \DateTimeImmutable
    {
        return $this->createdAt;
    }

    public function editedAt(): ?\DateTimeImmutable
    {
        return $this->editedAt;
    }

    public function deletedAt(): ?\DateTimeImmutable
    {
        return $this->deletedAt;
    }

    public function deletedBy(): ?string
    {
        return $this->deletedBy;
    }
}
