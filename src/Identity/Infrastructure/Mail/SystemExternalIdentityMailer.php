<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Identity\Infrastructure\Mail;

use Foresi\Identity\Application\Provider\ExternalIdentityChange;
use Foresi\Identity\Application\Provider\ExternalIdentityNotice;
use Foresi\Identity\Domain\User;
use Foresi\Instance\Application\InstanceClock;
use Foresi\Shared\Application\SystemMail;
use Foresi\Shared\Application\SystemMailer;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * The notice of an account at a provider linked or unlinked (ADR 0060), in the
 * person's language, to their sign-in e-mail. Without system mail the change is
 * logged and the person is not told, as with a passkey.
 */
final readonly class SystemExternalIdentityMailer implements ExternalIdentityNotice
{
    public function __construct(
        private SystemMailer $mailer,
        private TranslatorInterface $translator,
        private InstanceClock $clock,
        private LoggerInterface $logger,
        #[Autowire(param: 'app.product_name')]
        private string $product,
    ) {
    }

    public function send(User $user, ExternalIdentityChange $change, string $providerName, ?string $account, \DateTimeImmutable $at): void
    {
        if (!$this->mailer->isConfigured()) {
            $this->logger->notice('No notice of the linked account was sent: system mail is not configured.', ['user' => $user->id(), 'change' => $change->value]);

            return;
        }
        $locale = $user->locale();
        $zone = $this->clock->timezone();
        $time = new \IntlDateFormatter($locale, \IntlDateFormatter::LONG, \IntlDateFormatter::SHORT, $zone)->format($at);
        $arguments = ['product' => $this->product, 'time' => \sprintf('%s (%s)', $time, $zone->getName()), 'email' => $user->email(), 'provider' => $providerName, 'account' => $account ?? '-'];
        $prefix = 'linked_accounts.mail.'.$change->value.'.';
        $subject = $this->translator->trans($prefix.'subject', $arguments, null, $locale);
        $paragraphs = [
            $this->translator->trans($prefix.'body', $arguments, null, $locale),
            $this->translator->trans('linked_accounts.mail.not_you', $arguments, null, $locale),
        ];
        $escape = static fn (string $value): string => htmlspecialchars($value, \ENT_QUOTES | \ENT_HTML5, 'UTF-8');
        $html = \sprintf('<p style="margin:0 0 16px;">%s</p><p style="margin:0;">%s</p>', $escape($paragraphs[0]), $escape($paragraphs[1]));
        $this->mailer->send(new SystemMail($user->email(), $subject, implode("\n\n", $paragraphs), $html, $locale));
    }
}
