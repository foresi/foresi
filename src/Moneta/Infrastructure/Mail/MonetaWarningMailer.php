<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Moneta\Infrastructure\Mail;

use Foresi\Identity\Contract\Owners;
use Foresi\Instance\Application\InstanceClock;
use Foresi\Moneta\Application\WarningMails;
use Foresi\Moneta\Domain\MonetaConnection;
use Foresi\Shared\Application\SystemMail;
use Foresi\Shared\Application\SystemMailer;
use Foresi\Shared\Application\SystemMailUnavailable;
use Foresi\Shared\Infrastructure\Http\ScreenUrls;
use Psr\Log\LoggerInterface;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Contracts\Translation\TranslatorInterface;
use Twig\Environment;

/**
 * Tells every owner, as system mail in their language, that a MONETA token is about to expire
 * or no longer works: the label of the connection, the day it expires and the link to the MONETA
 * page. It never carries the token, which the mailer is never given.
 *
 * A mail that cannot be queued, because the installation has no system mailer, is logged; so
 * is any other failure of one owner's mail, and the others are still told. Nothing is thrown:
 * a warning must not stop the read of the accounts.
 */
final readonly class MonetaWarningMailer implements WarningMails
{
    /** The settings of the connection, which the warning links to when the instance has screens. */
    public const string SETTINGS_ROUTE = 'app_moneta';

    public function __construct(
        private SystemMailer $mailer,
        private Owners $owners,
        private TranslatorInterface $translator,
        private Environment $twig,
        private ScreenUrls $urls,
        private InstanceClock $instanceClock,
        private LoggerInterface $logger,
    ) {
    }

    public function expiring(MonetaConnection $connection, int $days): bool
    {
        return $this->notify($connection, 'expiring', $days);
    }

    public function broken(MonetaConnection $connection): bool
    {
        return $this->notify($connection, 'broken', null);
    }

    private function notify(MonetaConnection $connection, string $kind, ?int $days): bool
    {
        try {
            $owners = $this->owners->list();
        } catch (\Throwable $e) {
            $this->logger->error('The owners were not told about the MONETA connection {connection}: they could not be listed ({class}).', ['connection' => $connection->id(), 'class' => $e::class]);

            return false;
        }

        $told = 0;
        foreach ($owners as $owner) {
            try {
                $this->mailer->send($this->mail($connection, $kind, $days, $owner['email'], $owner['locale']));
                ++$told;
            } catch (SystemMailUnavailable|\InvalidArgumentException $e) {
                $this->logger->warning('An owner was not told about the MONETA connection {connection}: {reason}', ['connection' => $connection->id(), 'reason' => $e->getMessage()]);
            } catch (\Throwable $e) {
                $this->logger->error('An owner was not told about the MONETA connection {connection}: the mail failed with {class}.', ['connection' => $connection->id(), 'class' => $e::class]);
            }
        }

        return $told > 0;
    }

    private function mail(MonetaConnection $connection, string $kind, ?int $days, string $to, string $locale): SystemMail
    {
        $expires = $connection->expiresAt();
        $date = $expires instanceof \DateTimeImmutable ? $this->date($expires, $locale) : null;
        $parameters = ['label' => $connection->label(), 'days' => $days ?? 0, 'date' => $date ?? ''];
        $context = [
            'locale' => $locale,
            'headline' => $this->translator->trans('moneta.mail.'.$kind.'.headline', $parameters, null, $locale),
            'expiry' => null === $date ? null : $this->translator->trans('moneta.mail.expiry', $parameters, null, $locale),
            'open' => $this->translator->trans('moneta.mail.open', [], null, $locale),
            'url' => $this->urls->of(self::SETTINGS_ROUTE, [], UrlGeneratorInterface::ABSOLUTE_URL),
        ];

        return new SystemMail(
            $to,
            $this->translator->trans('moneta.mail.'.$kind.'.subject', $parameters, null, $locale),
            trim($this->twig->render('@Moneta/mail/warning.txt.twig', $context)),
            $this->twig->render('@Moneta/mail/warning.html.twig', $context),
            $locale,
        );
    }

    /**
     * The day in the zone of the instance and the format of the language. The stored value is the
     * wall clock of UTC, whatever zone the reader gives it.
     */
    private function date(\DateTimeImmutable $expires, string $locale): string
    {
        $utc = new \DateTimeImmutable($expires->format('Y-m-d H:i:s'), new \DateTimeZone('UTC'));
        $zone = $this->instanceClock->timezone();
        $formatter = new \IntlDateFormatter($locale, \IntlDateFormatter::MEDIUM, \IntlDateFormatter::NONE, $zone);
        $text = $formatter->format($utc->setTimezone($zone));

        return false === $text ? $utc->setTimezone($zone)->format('Y-m-d') : $text;
    }
}
