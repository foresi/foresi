<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Work\Application;

use Foresi\Audit\Application\AuditActor;
use Foresi\Identity\Application\People;
use Foresi\Identity\Contract\MembershipRef;
use Foresi\Identity\Domain\Membership;
use Foresi\Work\Domain\Notification;
use Foresi\Work\Domain\NotificationKind;
use Foresi\Work\Domain\Task;
use Foresi\Work\Domain\TaskComment;
use Psr\Clock\ClockInterface;

/**
 * Puts what happened on a task into the inboxes of the people it concerns:
 * a mention, becoming responsible, a comment or a status change of a task
 * they watch, a task shared with them. The commands call it right after the
 * change, inside their unit of work, so the inbox is saved with the change or
 * not at all; mail is sent later from the rows.
 *
 * Nobody hears about their own action (Asana, GitHub). Only active people who
 * see the task hear about it, and only the people of the organisation about
 * an internal comment, which guests never read. Each event goes to a person's
 * open row of the task, or opens one; one action tells each person once.
 *
 * Sharing tells only the person a task is shared with directly; a shared
 * project or section tells nobody, as it would mean a row for every task in it.
 *
 * A mention or becoming responsible is queued for an e-mail, sent after a
 * short delay, for a person who wants such e-mail at once; the rest waits for
 * the daily digest (NotificationMailing).
 */
final readonly class Notifier
{
    public function __construct(
        private Notifications $notifications,
        private Tasks $tasks,
        private WorkVisibility $visibility,
        private People $people,
        private AuditActor $auditActor,
        private ClockInterface $clock,
        private NotificationMailing $mailing,
        private NotificationMailQueue $mailQueue,
    ) {
    }

    /**
     * A new comment: the people it mentions hear of the mention, the other
     * watchers of the comment.
     *
     * @param list<Membership> $mentioned
     */
    public function commented(TaskComment $comment, array $mentioned): void
    {
        $this->mentioned($comment, $mentioned);
        $skip = [];
        foreach ($mentioned as $membership) {
            $skip[$membership->id()] = true;
        }
        foreach ($this->tasks->watchers($comment->task()) as $watcher) {
            $membership = $watcher->membership();
            if (!isset($skip[$membership->id()])) {
                $this->tell($membership, $comment->task(), NotificationKind::Commented, $comment->isInternal());
            }
        }
    }

    /**
     * People a comment mentions, when it is written or when an edit adds them.
     *
     * @param list<Membership> $mentioned
     */
    public function mentioned(TaskComment $comment, array $mentioned): void
    {
        foreach ($mentioned as $membership) {
            $this->tell($membership, $comment->task(), NotificationKind::Mentioned, $comment->isInternal(), comment: $comment);
        }
    }

    public function assigned(Task $task, Membership $responsible): void
    {
        $this->tell($responsible, $task, NotificationKind::Assigned);
    }

    public function statusChanged(Task $task): void
    {
        foreach ($this->tasks->watchers($task) as $watcher) {
            $this->tell($watcher->membership(), $task, NotificationKind::StatusChanged);
        }
    }

    /**
     * The share is not saved yet when this is called; a task shared with a
     * person, who is active as only they are shared with, is one they see.
     */
    public function shared(Task $task, Membership $membership): void
    {
        $this->tell($membership, $task, NotificationKind::Shared, false, false);
    }

    private function tell(MembershipRef $recipient, Task $task, NotificationKind $kind, bool $internal = false, bool $checkSight = true, ?TaskComment $comment = null): void
    {
        $actor = $this->actor();
        if (!$actor instanceof Membership || $actor->id() === $recipient->id()) {
            return;
        }
        if ($internal && !$recipient->isStaff()) {
            return;
        }
        if ($checkSight && !$this->visibility->canMembershipSeeTask($recipient, $task)) {
            return;
        }
        $now = $this->clock->now();
        $open = $this->notifications->openFor($recipient, $task);
        if ($open instanceof Notification) {
            $open->record($kind, $actor, $now);
        } else {
            $open = new Notification($recipient, $task, $kind, $actor, $now);
            $this->notifications->add($open);
        }
        if ($this->mailing->wantsAtOnce($recipient, $kind)) {
            $this->mailQueue->queue(new SendNotificationMail($open->id(), $kind->value, $actor->id(), $comment?->id()));
        }
    }

    /**
     * The membership of the signed-in person, who did what happened.
     */
    private function actor(): ?Membership
    {
        $userId = $this->auditActor->userId();

        return null === $userId ? null : $this->people->membershipOf($userId);
    }
}
