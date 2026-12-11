<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Tests\Moneta\Infrastructure;

use Foresi\Identity\Domain\Role;
use Foresi\Instance\Application\InstanceClock;
use Foresi\Moneta\Application\MonetaAccounts;
use Foresi\Moneta\Application\MonetaConnections;
use Foresi\Moneta\Domain\MonetaAccount;
use Foresi\Moneta\Domain\MonetaConnection;
use Foresi\Moneta\Infrastructure\Controller\MonetaController;
use Foresi\Moneta\Infrastructure\Navigation\MonetaNotices;
use Foresi\Shared\Domain\Currency;
use Foresi\Tests\Moneta\Support\MonetaTestCase;
use Foresi\Ui\Contract\Notice\ShellNotice;
use Symfony\Component\Clock\Clock;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * What the owners are told on every page about their MONETA connections.
 */
final class MonetaNoticesTest extends MonetaTestCase
{
    private const string NOW = '2026-12-07 12:00:00';

    private ?string $route = null;

    protected function setUp(): void
    {
        parent::setUp();
        Clock::set(new MockClock(self::NOW, 'UTC'));
        self::getContainer()->get(TranslatorInterface::class)->setLocale('en');
    }

    public function testNoticesAreForOwnersOnly(): void
    {
        $this->connection('2026-12-10 10:00:00');
        $this->role = Role::Member;
        self::assertSame([], $this->notices(), 'A member is told nothing.');

        $this->role = null;
        self::assertSame([], $this->notices(), 'Neither is a person without a membership.');

        $this->role = Role::Owner;
        self::assertCount(1, $this->notices());
    }

    public function testNothingOnThePageOfMoneta(): void
    {
        $this->connection('2026-12-10 10:00:00');
        $this->route = MonetaController::ROUTE;

        self::assertSame([], $this->notices());
    }

    public function testATokenExpiringWithinFourteenDaysIsAWarning(): void
    {
        $this->connection('2026-12-21 10:00:00');
        $this->connection('2026-12-22 10:00:00', 'Later');

        $notices = $this->notices();

        self::assertCount(1, $notices);
        self::assertSame('warning', $notices[0]->tone);
        self::assertStringContainsString('"Main" expires in 14 days', $notices[0]->text);
        self::assertSame('/settings/connections/moneta', $notices[0]->href);
    }

    public function testARejectedOrExpiredTokenIsAnError(): void
    {
        $connection = $this->connection('2027-06-01 10:00:00');
        $connection->reject('rejected', 'The token was refused.', new \DateTimeImmutable(self::NOW));
        $expired = $this->connection('2026-12-01 10:00:00', 'Old');
        $expired->expire(new \DateTimeImmutable(self::NOW));
        $this->em->flush();

        $notices = $this->notices();

        self::assertCount(2, $notices);
        self::assertSame(['error', 'error'], array_map(static fn (ShellNotice $notice): string => $notice->tone, $notices));
        self::assertStringContainsString('"Main" no longer works', $notices[0]->text);
        self::assertStringContainsString('"Old" no longer works', $notices[1]->text);
    }

    public function testTheStaleNoticeAfterTwentyFourHours(): void
    {
        $connection = $this->connection('2027-06-01 10:00:00');
        $fresh = $this->account($connection, 'A1', self::IBAN);
        $fresh->synced(new \DateTimeImmutable('2026-12-06'), new \DateTimeImmutable('2026-12-06 12:30:00'));
        $stale = $this->account($connection, 'A2', self::OTHER_IBAN);
        $stale->synced(new \DateTimeImmutable('2026-12-05'), new \DateTimeImmutable('2026-12-06 11:30:00'));
        $off = $this->account($connection, 'A3', 'CZ5306000000000098765431');
        $off->synced(new \DateTimeImmutable('2026-12-01'), new \DateTimeImmutable('2026-12-01 11:30:00'));
        $off->disableSync();
        $this->em->flush();

        $notices = $this->notices();

        self::assertCount(1, $notices);
        self::assertSame('warning', $notices[0]->tone);
        self::assertSame('The account '.self::OTHER_IBAN.' has not been downloaded from MONETA for over 24 hours.', $notices[0]->text);
    }

    public function testAnAccountThatWasReadButNeverDownloadedIsStaleToo(): void
    {
        $connection = $this->connection('2027-06-01 10:00:00');
        $failing = $this->account($connection, 'A1', self::IBAN);
        $failing->failed('unavailable', 'MONETA is not available.', new \DateTimeImmutable('2026-12-07 09:00:00'));
        $this->account($connection, 'A2', self::OTHER_IBAN);
        $this->em->flush();

        $notices = $this->notices();

        self::assertCount(1, $notices, 'an account switched on that was not read yet is no notice');
        self::assertSame('The account '.self::IBAN.' has not been downloaded from MONETA for over 24 hours.', $notices[0]->text);
    }

    /**
     * @return list<ShellNotice>
     */
    private function notices(): array
    {
        $container = self::getContainer();
        $request = new Request();
        if (null !== $this->route) {
            $request->attributes->set('_route', $this->route);
        }
        $requests = new RequestStack([$request]);
        $notices = new MonetaNotices(
            $container->get(MonetaConnections::class),
            $container->get(MonetaAccounts::class),
            $this->ownerCheck(),
            $container->get(InstanceClock::class),
            Clock::get(),
            $container->get(UrlGeneratorInterface::class),
            $container->get(TranslatorInterface::class),
            $requests,
        );

        return array_values([...$notices->notices()]);
    }

    private function connection(string $expires, string $label = 'Main'): MonetaConnection
    {
        $connection = new MonetaConnection($label, 'sealed-token', new \DateTimeImmutable($expires), 'user-1', new \DateTimeImmutable('2026-12-01 10:00:00'));
        self::getContainer()->get(MonetaConnections::class)->add($connection);
        $this->em->flush();

        return $connection;
    }

    private function account(MonetaConnection $connection, string $monetaId, string $iban): MonetaAccount
    {
        $account = new MonetaAccount($connection, $monetaId, $iban, Currency::of('CZK'), 'Business account', 'Example Firm s.r.o.');
        $account->enableSync(new \DateTimeImmutable('2026-12-01'));
        self::getContainer()->get(MonetaAccounts::class)->add($account);

        return $account;
    }
}
