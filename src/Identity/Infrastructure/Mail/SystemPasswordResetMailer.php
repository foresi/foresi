<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Identity\Infrastructure\Mail;

use Foresi\Identity\Application\PasswordResetMail;
use Foresi\Identity\Domain\User;
use Foresi\Shared\Application\SystemMail;
use Foresi\Shared\Application\SystemMailer;
use Foresi\Shared\Infrastructure\Http\ScreenUrls;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Routing\RequestContext;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * The link that sets a new password, in the person's language: who asked for
 * what, the link, how long and how often it works, and that the mail can be
 * ignored. The link is built on the installation's own address, DEFAULT_URI,
 * never on the Host header of the request that asked for it, so nobody can make
 * the mail point at another site (OWASP Forgot Password Cheat Sheet).
 */
final readonly class SystemPasswordResetMailer implements PasswordResetMail
{
    /** The page that takes the new password, which exists with Ui only (Integration/Ui). */
    public const string RESET_ROUTE = 'app_password_reset';

    public function __construct(
        private SystemMailer $mailer,
        private TranslatorInterface $translator,
        private UrlGeneratorInterface $urls,
        private ScreenUrls $screens,
        #[Autowire(env: 'DEFAULT_URI')]
        private string $base,
        #[Autowire(param: 'app.product_name')]
        private string $product,
    ) {
    }

    public function isConfigured(): bool
    {
        return $this->mailer->isConfigured();
    }

    public function available(): bool
    {
        return null !== $this->screens->of(self::RESET_ROUTE, ['token' => str_repeat('a', 43)]);
    }

    public function send(User $user, #[\SensitiveParameter] string $token, \DateTimeImmutable $expiresAt): void
    {
        $locale = $user->locale();
        $arguments = ['product' => $this->product, 'name' => $user->displayName(), 'email' => $user->email(), 'minutes' => User::PASSWORD_RESET_VALID_MINUTES];
        $subject = $this->translator->trans('password.reset_mail.subject', $arguments, null, $locale);
        $intro = $this->translator->trans('password.reset_mail.intro', $arguments, null, $locale);
        $action = $this->translator->trans('password.reset_mail.action', [], null, $locale);
        $validity = $this->translator->trans('password.reset_mail.validity', $arguments, null, $locale);
        $ignore = $this->translator->trans('password.reset_mail.ignore', $arguments, null, $locale);
        $link = $this->link($token);
        $escape = static fn (string $value): string => htmlspecialchars($value, \ENT_QUOTES | \ENT_HTML5, 'UTF-8');
        $html = \sprintf(
            '<p style="margin:0 0 16px;">%s</p><p style="margin:0 0 16px;"><a href="%s" style="color:#2f4a3a;font-weight:bold;">%s</a></p><p style="margin:0 0 16px;">%s</p><p style="margin:0;color:#616e7c;">%s</p>',
            $escape($intro),
            $escape($link),
            $escape($action),
            $escape($validity),
            $escape($ignore),
        );

        $this->mailer->send(new SystemMail($user->email(), $subject, implode("\n\n", [$intro, $action.":\n".$link, $validity, $ignore]), $html, $locale));
    }

    private function link(#[\SensitiveParameter] string $token): string
    {
        $context = $this->urls->getContext();
        $this->urls->setContext(RequestContext::fromUri($this->base));
        try {
            return $this->urls->generate(self::RESET_ROUTE, ['token' => $token], UrlGeneratorInterface::ABSOLUTE_URL);
        } finally {
            $this->urls->setContext($context);
        }
    }
}
