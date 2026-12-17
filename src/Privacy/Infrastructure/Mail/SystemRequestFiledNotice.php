<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Privacy\Infrastructure\Mail;

use Foresi\Identity\Application\People;
use Foresi\Identity\Application\UserRepository;
use Foresi\Identity\Domain\Role;
use Foresi\Privacy\Application\SelfService\RequestFiledNotice;
use Foresi\Privacy\Domain\PrivacyRequest;
use Foresi\Shared\Application\SystemMail;
use Foresi\Shared\Application\SystemMailer;
use Foresi\Shared\Application\SystemMailUnavailable;
use Foresi\Shared\Infrastructure\Http\ScreenUrls;
use Psr\Log\LoggerInterface;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Tells each active owner by system mail, in their language, that a person
 * filed a request from their profile: its kind, its due day and the link to
 * it. The mail names nobody; the owner sees who in Foresi.
 */
final readonly class SystemRequestFiledNotice implements RequestFiledNotice
{
    public const string ROUTE = 'privacy_request';

    public function __construct(
        private SystemMailer $mailer,
        private People $people,
        private UserRepository $users,
        private TranslatorInterface $translator,
        private ScreenUrls $screens,
        private LoggerInterface $logger,
    ) {
    }

    public function filed(PrivacyRequest $request): void
    {
        if (!$this->mailer->isConfigured()) {
            return;
        }
        $link = $this->screens->of(self::ROUTE, ['id' => $request->id()], UrlGeneratorInterface::ABSOLUTE_URL);
        foreach ($this->people->all() as $person) {
            if (!$person->active || Role::Owner !== $person->role || $person->userId === $request->userId()) {
                continue;
            }
            $locale = $this->users->findById($person->userId)?->locale() ?? 'en';
            try {
                $this->mailer->send($this->mail($person->email, $request, $link, $locale));
            } catch (SystemMailUnavailable|\InvalidArgumentException $failure) {
                $this->logger->warning('An owner could not be told of a privacy request a person filed: {reason}', ['reason' => $failure->getMessage(), 'request' => $request->id()]);
            }
        }
    }

    private function mail(string $to, PrivacyRequest $request, ?string $link, string $locale): SystemMail
    {
        $arguments = [
            'kind' => $this->translator->trans('privacy.kind.'.$request->kind()->value, [], null, $locale),
            'due' => $request->dueOn()->format($this->translator->trans('format.date', [], null, $locale)),
        ];
        $subject = $this->translator->trans('privacy.filed_mail.subject', $arguments, null, $locale);
        $intro = $this->translator->trans('privacy.filed_mail.intro', $arguments, null, $locale);
        $due = $this->translator->trans('privacy.filed_mail.due', $arguments, null, $locale);
        $action = $this->translator->trans('privacy.filed_mail.action', [], null, $locale);
        $escape = static fn (string $value): string => htmlspecialchars($value, \ENT_QUOTES | \ENT_HTML5, 'UTF-8');
        $text = implode("\n\n", null === $link ? [$intro, $due] : [$intro, $due, $action.":\n".$link]);
        $html = \sprintf('<p style="margin:0 0 16px;">%s</p><p style="margin:0 0 16px;">%s</p>', $escape($intro), $escape($due));
        if (null !== $link) {
            $html .= \sprintf('<p style="margin:0;"><a href="%s" style="color:#2f4a3a;font-weight:bold;">%s</a></p>', $escape($link), $escape($action));
        }

        return new SystemMail($to, $subject, $text, $html, $locale);
    }
}
