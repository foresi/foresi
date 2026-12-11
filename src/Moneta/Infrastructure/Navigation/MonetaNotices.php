<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Moneta\Infrastructure\Navigation;

use Foresi\Identity\Application\OwnerCheck;
use Foresi\Instance\Application\InstanceClock;
use Foresi\Moneta\Application\ExpiryWarnings;
use Foresi\Moneta\Application\MonetaAccounts;
use Foresi\Moneta\Application\MonetaConnections;
use Foresi\Moneta\Domain\ConnectionState;
use Foresi\Moneta\Domain\MonetaAccount;
use Foresi\Moneta\Infrastructure\Controller\MonetaController;
use Foresi\Ui\Contract\Notice\ShellNotice;
use Foresi\Ui\Contract\Notice\ShellNoticeProvider;
use Psr\Clock\ClockInterface;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Tells the owners on every page about the MONETA connections: a token that expires within
 * 14 days, a token that no longer works, and an account that was not read for over 24 hours.
 * All lead to the MONETA page, which does not repeat them. Nobody else is shown them, as only
 * the owners can do anything about a token.
 */
final readonly class MonetaNotices implements ShellNoticeProvider
{
    /** The hours after which an account that was not read is reported. */
    private const int STALE_HOURS = 24;

    public function __construct(
        private MonetaConnections $connections,
        private MonetaAccounts $accounts,
        private OwnerCheck $owners,
        private InstanceClock $instanceClock,
        private ClockInterface $clock,
        private UrlGeneratorInterface $urls,
        private TranslatorInterface $translator,
        private RequestStack $requests,
    ) {
    }

    public function notices(): iterable
    {
        if (!$this->owners->isOwner() || MonetaController::ROUTE === $this->requests->getCurrentRequest()?->attributes->get('_route')) {
            return;
        }
        $href = $this->urls->generate(MonetaController::ROUTE);
        $link = $this->translator->trans('moneta.notice.link');
        $today = $this->instanceClock->today();
        $staleBefore = \DateTimeImmutable::createFromInterface($this->clock->now())->setTimezone(new \DateTimeZone('UTC'))->modify('-'.self::STALE_HOURS.' hours');

        foreach ($this->connections->all() as $connection) {
            $parameters = ['label' => $connection->label()];
            if (ConnectionState::Active !== $connection->state()) {
                yield new ShellNotice('error', $this->translator->trans('moneta.notice.broken', $parameters), $link, $href);

                continue;
            }
            $days = ExpiryWarnings::daysLeft($connection, $today);
            if (null !== $days && $days >= 0 && $days <= ExpiryWarnings::FIRST_WARNING_DAYS) {
                yield new ShellNotice('warning', $this->translator->trans('moneta.notice.expiring', $parameters + ['days' => $days]), $link, $href);
            }
            foreach ($this->accounts->ofConnection($connection->id()) as $account) {
                if ($account->isSyncEnabled() && !$account->isUnseen() && $this->isStale($account, $staleBefore)) {
                    yield new ShellNotice('warning', $this->translator->trans('moneta.notice.stale', ['iban' => $account->iban()]), $link, $href);
                }
            }
        }
    }

    /**
     * Not downloaded for over a day, or read and never downloaded at all; one switched on that
     * was not read yet is not.
     */
    private function isStale(MonetaAccount $account, \DateTimeImmutable $staleBefore): bool
    {
        $last = $account->lastSuccessAt();
        if (!$last instanceof \DateTimeImmutable) {
            return $account->lastPolledAt() instanceof \DateTimeImmutable;
        }

        return $this->utc($last) < $staleBefore;
    }

    /**
     * Stored as the wall clock of UTC, whatever zone the reader gives it.
     */
    private function utc(\DateTimeImmutable $stored): \DateTimeImmutable
    {
        return new \DateTimeImmutable($stored->format('Y-m-d H:i:s'), new \DateTimeZone('UTC'));
    }
}
