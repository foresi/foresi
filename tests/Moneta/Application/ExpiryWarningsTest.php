<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Tests\Moneta\Application;

use Foresi\Identity\Contract\Owners;
use Foresi\Instance\Application\InstanceClock;
use Foresi\Moneta\Application\ExpiryWarnings;
use Foresi\Moneta\Application\MonetaConnections;
use Foresi\Moneta\Domain\MonetaConnection;
use Foresi\Moneta\Infrastructure\Mail\MonetaWarningMailer;
use Foresi\Shared\Application\Sealer;
use Foresi\Shared\Application\SystemMailer;
use Foresi\Shared\Application\TransactionalWork;
use Foresi\Shared\Infrastructure\Http\ScreenUrls;
use Foresi\Tests\Moneta\Support\MonetaTestCase;
use Foresi\Tests\Moneta\Support\RecordingLogger;
use Foresi\Tests\Moneta\Support\RecordingWarningMails;
use Foresi\Tests\Shared\Infrastructure\Mail\RecordingSystemMailer;
use Foresi\Tests\Shared\Support\ScreenAddress;
use Psr\Log\LoggerInterface;
use Symfony\Contracts\Translation\TranslatorInterface;
use Twig\Environment;

/**
 * The warnings about a token: 14 and 3 days before it expires, and once when it stops working.
 */
final class ExpiryWarningsTest extends MonetaTestCase
{
    private const string EXPIRES = '2026-12-31 10:00:00';

    private RecordingWarningMails $mails;

    protected function setUp(): void
    {
        parent::setUp();
        $this->mails = new RecordingWarningMails();
    }

    public function testNoWarningMoreThanFourteenDaysBefore(): void
    {
        $connection = $this->connection();
        $warnings = $this->warnings();

        self::assertNull($warnings->due($connection, $this->day('2026-12-16')), '15 days before');
        $warnings->send($connection, $this->day('2026-12-16'));

        self::assertSame([], $this->mails->sent);
    }

    public function testTheFourteenDayMailGoesOutOnce(): void
    {
        $connection = $this->connection();
        $warnings = $this->warnings();

        self::assertSame(14, $warnings->due($connection, $this->day('2026-12-17')));
        $warnings->send($connection, $this->day('2026-12-17'));
        $warnings->send($connection, $this->day('2026-12-17'));
        $warnings->send($connection, $this->day('2026-12-20'));

        self::assertSame(['expiring:14'], $this->mails->sent);
        self::assertNull($warnings->due($connection, $this->day('2026-12-20')));
    }

    public function testTheThreeDayMailGoesOutOnce(): void
    {
        $connection = $this->connection();
        $warnings = $this->warnings();
        $warnings->send($connection, $this->day('2026-12-17'));

        self::assertSame(3, $warnings->due($connection, $this->day('2026-12-28')));
        $warnings->send($connection, $this->day('2026-12-28'));
        $warnings->send($connection, $this->day('2026-12-29'));
        $warnings->send($connection, $this->day('2026-12-30'));

        self::assertSame(['expiring:14', 'expiring:3'], $this->mails->sent);
    }

    public function testATokenFirstMetWithinThreeDaysIsWarnedOnce(): void
    {
        $connection = $this->connection();
        $warnings = $this->warnings();

        $warnings->send($connection, $this->day('2026-12-29'));
        $warnings->send($connection, $this->day('2026-12-30'));

        self::assertSame(['expiring:2'], $this->mails->sent, 'The mail says how many days are left.');
    }

    public function testALaterExpiryAllowsTheWarningsAgain(): void
    {
        $connection = $this->connection();
        $warnings = $this->warnings();
        $warnings->send($connection, $this->day('2026-12-17'));
        $warnings->send($connection, $this->day('2026-12-28'));

        $connection->checked(new \DateTimeImmutable('2027-03-31 10:00:00'), new \DateTimeImmutable('2026-12-29 10:00:00'));
        self::assertNull($warnings->due($connection, $this->day('2026-12-29')));
        $warnings->send($connection, $this->day('2027-03-17'));
        $warnings->send($connection, $this->day('2027-03-28'));

        self::assertSame(['expiring:14', 'expiring:3', 'expiring:14', 'expiring:3'], $this->mails->sent);
    }

    public function testAWarningThatReachedNoOneIsTriedAgain(): void
    {
        $connection = $this->connection();
        $warnings = $this->warnings();
        $this->mails->reaches = false;

        $warnings->send($connection, $this->day('2026-12-17'));
        $this->mails->reaches = true;
        $warnings->send($connection, $this->day('2026-12-18'));
        $warnings->send($connection, $this->day('2026-12-19'));

        self::assertSame(['expiring:14', 'expiring:13'], $this->mails->sent);
    }

    public function testARejectedConnectionMailsTheOwnersOnce(): void
    {
        $connection = $this->connection();
        $warnings = $this->warnings();
        $connection->reject('rejected', 'The token was refused.', new \DateTimeImmutable('2026-12-07 10:00:00'));

        $warnings->send($connection, $this->day('2026-12-07'));
        $warnings->send($connection, $this->day('2026-12-07'));
        $warnings->send($connection, $this->day('2026-12-08'));

        self::assertSame(['broken'], $this->mails->sent);
    }

    public function testANewTokenAllowsTheBrokenMailAgain(): void
    {
        $connection = $this->connection();
        $warnings = $this->warnings();
        $connection->expire(new \DateTimeImmutable('2026-12-07 10:00:00'));
        $warnings->send($connection, $this->day('2026-12-07'));

        $connection->replaceToken('sealed-new', new \DateTimeImmutable('2027-12-31'), new \DateTimeImmutable('2026-12-08 10:00:00'));
        $connection->reject('rejected', 'The token was refused.', new \DateTimeImmutable('2026-12-09 10:00:00'));
        $warnings->send($connection, $this->day('2026-12-09'));

        self::assertSame(['broken', 'broken'], $this->mails->sent);
    }

    public function testOnTheDayOfTheExpiryTheThreeDayWarningIsStillDue(): void
    {
        self::assertSame(3, $this->warnings()->due($this->connection(), $this->day('2026-12-31')));
    }

    public function testAConnectionThatStoppedWorkingIsOwedNoExpiryWarning(): void
    {
        $connection = $this->connection();
        $connection->reject('rejected', 'The token was refused.', new \DateTimeImmutable('2026-12-29 10:00:00'));

        self::assertNull($this->warnings()->due($connection, $this->day('2026-12-29')));
    }

    public function testATokenWithoutAnExpiryIsOwedNoWarning(): void
    {
        $connection = new MonetaConnection('Main account', 'sealed-token', null, 'user-1', new \DateTimeImmutable('2026-12-01 10:00:00'));

        self::assertNull(ExpiryWarnings::daysLeft($connection, $this->day('2026-12-17')));
        self::assertNull($this->warnings()->due($connection, $this->day('2026-12-17')));
    }

    public function testTheDaysLeftAreWholeDaysAndNegativeAfterTheExpiry(): void
    {
        $connection = $this->connection();

        self::assertSame(1, ExpiryWarnings::daysLeft($connection, $this->day('2026-12-30')));
        self::assertSame(0, ExpiryWarnings::daysLeft($connection, $this->day('2026-12-31')));
        self::assertSame(-1, ExpiryWarnings::daysLeft($connection, $this->day('2027-01-01')));
    }

    public function testAMailFailureIsLoggedNotThrown(): void
    {
        $connection = $this->connection();
        $logger = new RecordingLogger();
        $mailer = $this->mailer(new RecordingSystemMailer(new \RuntimeException('smtp down')), $logger);
        $warnings = new ExpiryWarnings($mailer, self::getContainer()->get(TransactionalWork::class));

        $warnings->send($connection, $this->day('2026-12-17'));

        self::assertNotSame([], $logger->records, 'The failure is logged.');
        self::assertSame(14, $warnings->due($connection, $this->day('2026-12-17')), 'No one was reached, so it is tried again.');
        self::assertStringNotContainsString(self::TOKEN, implode("\n", $logger->records));
    }

    public function testTheMailDoesNotContainTheToken(): void
    {
        $sealed = self::getContainer()->get(Sealer::class)->seal(self::TOKEN);
        $connection = $this->connection($sealed);
        $system = new RecordingSystemMailer();
        $warnings = new ExpiryWarnings($this->mailer($system, new RecordingLogger()), self::getContainer()->get(TransactionalWork::class));

        $warnings->send($connection, $this->day('2026-12-17'));
        $connection->reject('rejected', 'The token was refused.', new \DateTimeImmutable('2026-12-18 10:00:00'));
        $warnings->send($connection, $this->day('2026-12-18'));

        // Two owners, an English and a Czech one, for the expiry and then for the broken token.
        self::assertCount(4, $system->sent);
        foreach ($system->sent as $mail) {
            $everything = $mail->subject."\n".$mail->text."\n".$mail->html;
            self::assertStringNotContainsString(self::TOKEN, $everything);
            self::assertStringNotContainsString($sealed, $everything);
            self::assertStringContainsString('Main account', $everything, 'The mail names the connection.');
            if (ScreenAddress::installed()) {
                self::assertMatchesRegularExpression('~https?://\S+/settings/connections/moneta~', $mail->text, 'The mail links to the MONETA page, absolute.');
            }
        }
        [$english, $czech, , $brokenCzech] = $system->sent;
        self::assertSame('owner@example.com', $english->to);
        self::assertSame('en', $english->locale);
        self::assertStringContainsString('14', $english->subject);
        self::assertStringContainsString('expires in 14 days', $english->text);
        self::assertStringContainsString('Dec 31, 2026', $english->text, 'The mail names the expiry date.');
        self::assertStringContainsString('Dec 31, 2026', (string) $english->html);
        self::assertSame('cs', $czech->locale);
        self::assertStringContainsString('MONETA token vyprší za 14 dní', $czech->subject);
        self::assertStringContainsString('31. 12. 2026', $czech->text);
        self::assertSame('MONETA token přestal fungovat', $brokenCzech->subject);
        self::assertStringContainsString('už nefunguje', $brokenCzech->text);
    }

    public function testTheSubjectCountsDaysInTheirLanguage(): void
    {
        $system = new RecordingSystemMailer();
        $mailer = $this->mailer($system, new RecordingLogger());
        $connection = $this->connection();

        $mailer->expiring($connection, 1);
        $mailer->expiring($connection, 2);

        $subjects = array_map(static fn (\Foresi\Shared\Application\SystemMail $mail): string => $mail->subject, $system->sent);
        self::assertSame(['The MONETA token expires in 1 day', 'MONETA token vyprší za 1 den', 'The MONETA token expires in 2 days', 'MONETA token vyprší za 2 dny'], $subjects);
    }

    private function connection(?string $sealed = null): MonetaConnection
    {
        $connection = new MonetaConnection('Main account', $sealed ?? 'sealed-token', new \DateTimeImmutable(self::EXPIRES), 'user-1', new \DateTimeImmutable('2026-12-01 10:00:00'));
        self::getContainer()->get(MonetaConnections::class)->add($connection);
        $this->em->flush();

        return $connection;
    }

    private function warnings(): ExpiryWarnings
    {
        return new ExpiryWarnings($this->mails, self::getContainer()->get(TransactionalWork::class));
    }

    private function day(string $day): \DateTimeImmutable
    {
        return new \DateTimeImmutable($day, new \DateTimeZone('UTC'));
    }

    private function mailer(SystemMailer $system, LoggerInterface $logger): MonetaWarningMailer
    {
        $container = self::getContainer();
        $owners = new class implements Owners {
            public function list(): array
            {
                return [['email' => 'owner@example.com', 'locale' => 'en'], ['email' => 'majitel@example.com', 'locale' => 'cs']];
            }
        };

        return new MonetaWarningMailer(
            $system,
            $owners,
            $container->get(TranslatorInterface::class),
            $container->get(Environment::class),
            $container->get(ScreenUrls::class),
            $container->get(InstanceClock::class),
            $logger,
        );
    }
}
