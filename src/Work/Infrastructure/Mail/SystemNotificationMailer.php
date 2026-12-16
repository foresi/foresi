<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Work\Infrastructure\Mail;

use Foresi\Identity\Application\MembershipDirectory;
use Foresi\Identity\Contract\MembershipRef;
use Foresi\Identity\Domain\Membership;
use Foresi\Shared\Application\Markdown;
use Foresi\Shared\Application\SystemMail;
use Foresi\Shared\Application\SystemMailer;
use Foresi\Work\Application\ManageNotificationPreferences;
use Foresi\Work\Application\NotificationMailer;
use Foresi\Work\Domain\Notification;
use Foresi\Work\Domain\NotificationKind;
use Foresi\Work\Domain\TaskComment;
use Symfony\Contracts\Translation\TranslatorInterface;
use Twig\Environment;

/**
 * The e-mails of notifications as system mail of the installation, in the
 * language of the recipient and with their organisation in the footer: who did
 * what on which task, a short plain excerpt of the comment of a mention, the
 * link to the task, to the settings, and one to stop that kind of e-mail, also
 * as the List-Unsubscribe header with one-click unsubscribing (RFC 8058).
 */
final readonly class SystemNotificationMailer implements NotificationMailer
{
    /** How much of a comment the e-mail of a mention quotes. */
    public const int EXCERPT = 280;

    public function __construct(
        private SystemMailer $mailer,
        private TranslatorInterface $translator,
        private Environment $twig,
        private NotificationLinks $links,
        private Markdown $markdown,
        private MembershipDirectory $directory,
    ) {
    }

    public function isConfigured(): bool
    {
        return $this->mailer->isConfigured();
    }

    public function immediate(Notification $notification, NotificationKind $kind, MembershipRef $actor, ?TaskComment $comment): void
    {
        $recipient = $notification->recipient();
        $locale = $recipient->locale();
        $task = $notification->task();
        $unsubscribe = $this->links->unsubscribe($recipient, $kind->value);
        $context = [
            'locale' => $locale,
            'event' => $this->translator->trans('work.history.entry', ['who' => $actor->displayName(), 'what' => $this->translator->trans('work.notifications.event.'.$kind->value, [], null, $locale)], null, $locale),
            'task' => $task->title(),
            'project' => $task->project()->name(),
            'excerpt' => $comment instanceof TaskComment ? self::excerpt($this->markdown->toHtml($comment->text())) : null,
            'taskUrl' => $this->links->task($task->id()),
            'settingsUrl' => $this->links->settings(),
            'unsubscribeUrl' => $unsubscribe,
            'unsubscribeLabel' => $this->translator->trans('work.notification_mail.unsubscribe.'.$kind->value, [], null, $locale),
        ];
        $subject = $this->translator->trans('work.notification_mail.subject.'.$kind->value, ['task' => $task->title()], null, $locale);
        $this->send($recipient, $locale, $subject, '@Work/email/notification', $context, $unsubscribe);
    }

    public function digest(MembershipRef $recipient, array $notifications): void
    {
        $locale = $recipient->locale();
        $projects = [];
        foreach ($notifications as $notification) {
            $task = $notification->task();
            $event = $this->translator->trans('work.history.entry', ['who' => $this->actorName($notification->actor(), $locale), 'what' => $this->translator->trans('work.notifications.event.'.$notification->kind()->value, [], null, $locale)], null, $locale);
            if ($notification->events() > 1) {
                $event = $this->translator->trans('work.notifications.more', ['event' => $event, 'count' => $notification->events() - 1], null, $locale);
            }
            $project = $task->project();
            $projects[$project->id()] ??= ['name' => $project->name(), 'rows' => []];
            $projects[$project->id()]['rows'][] = ['task' => $task->title(), 'url' => $this->links->task($task->id()), 'event' => $event];
        }
        $unsubscribe = $this->links->unsubscribe($recipient, ManageNotificationPreferences::DIGEST);
        $context = [
            'locale' => $locale,
            'count' => \count($notifications),
            'projects' => array_values($projects),
            'inboxUrl' => $this->links->inbox(),
            'settingsUrl' => $this->links->settings(),
            'unsubscribeUrl' => $unsubscribe,
            'unsubscribeLabel' => $this->translator->trans('work.notification_mail.unsubscribe.digest', [], null, $locale),
        ];
        $subject = $this->translator->trans('work.notification_mail.subject.digest', ['count' => \count($notifications)], null, $locale);
        $this->send($recipient, $locale, $subject, '@Work/email/digest', $context, $unsubscribe);
    }

    /**
     * The text of rendered Markdown, on one line and cut at a word near the limit.
     */
    public static function excerpt(string $html): string
    {
        $text = trim((string) preg_replace('/\s+/u', ' ', html_entity_decode(strip_tags(str_replace(['</p>', '<br>', '<br />', '</li>'], ' ', $html)), \ENT_QUOTES | \ENT_HTML5, 'UTF-8')));
        if (mb_strlen($text) <= self::EXCERPT) {
            return $text;
        }
        $cut = mb_substr($text, 0, self::EXCERPT);
        $space = mb_strrpos($cut, ' ');

        return rtrim(false === $space || $space < self::EXCERPT / 2 ? $cut : mb_substr($cut, 0, $space), ' ,.;:').'…';
    }

    /**
     * @param array<string, mixed> $context
     */
    private function send(MembershipRef $recipient, string $locale, string $subject, string $template, array $context, ?string $unsubscribe): void
    {
        $this->mailer->send(new SystemMail(
            $recipient->email(),
            $subject,
            trim($this->twig->render($template.'.txt.twig', $context)),
            $this->twig->render($template.'.html.twig', $context),
            $locale,
            $this->organisation($recipient),
            null === $unsubscribe ? [] : ['List-Unsubscribe' => '<'.$unsubscribe.'>', 'List-Unsubscribe-Post' => 'List-Unsubscribe=One-Click'],
        ));
    }

    private function organisation(MembershipRef $recipient): ?string
    {
        return $this->directory->organisationOf($recipient->userId())?->name;
    }

    /**
     * An erased person is a former user in the recipient's language (ADR 0058).
     */
    private function actorName(MembershipRef $actor, string $locale): string
    {
        return $actor instanceof Membership && $actor->user()->isErased()
            ? $this->translator->trans('people.former_user', [], null, $locale)
            : $actor->displayName();
    }
}
