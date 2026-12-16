<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Tests\Moneta\Integration\Invoicing;

use Foresi\Banking\Contract\MovementDirection;
use Foresi\Banking\Contract\StatementIntake;
use Foresi\Instance\Application\InstanceClock;
use Foresi\Invoicing\Application\PaymentState;
use Foresi\Moneta\Application\Api\MonetaBalance;
use Foresi\Moneta\Application\Api\MonetaEntry;
use Foresi\Moneta\Application\ExpiryWarnings;
use Foresi\Moneta\Application\MonetaAccounts;
use Foresi\Moneta\Application\MonetaConnections;
use Foresi\Moneta\Application\MonetaFailure;
use Foresi\Moneta\Application\StatementBuilder;
use Foresi\Moneta\Application\SyncMonetaAccounts;
use Foresi\Moneta\Domain\ConnectionState;
use Foresi\Moneta\Domain\MonetaAccount;
use Foresi\Moneta\Domain\MonetaConnection;
use Foresi\Party\Application\FirmBankAccounts;
use Foresi\Shared\Application\Sealer;
use Foresi\Shared\Application\TransactionalWork;
use Foresi\Shared\Domain\Currency;
use Foresi\Shared\Domain\Money;
use Foresi\Tests\Banking\Integration\Invoicing\Support\InvoiceBankingTestCase;
use Foresi\Tests\Moneta\Support\FakeMonetaClient;
use Foresi\Tests\Moneta\Support\RecordingLogger;
use Foresi\Tests\Moneta\Support\RecordingWarningMails;
use Foresi\Tests\Party\Support\FirmAccounts;
use Foresi\Tests\Support\Scalars;
use Symfony\Component\Clock\Clock;
use Symfony\Component\Clock\MockClock;

/**
 * The hourly read of the accounts of a MONETA connection, against a fake bank, an
 * issued invoice and the real intake of Banking.
 */
final class SyncMonetaAccountsTest extends InvoiceBankingTestCase
{
    private const string TOKEN = 'plain-token-value-0123456789';
    private const string NOON = '2026-11-20 12:00:00';

    private FakeMonetaClient $bank;
    private RecordingWarningMails $warnings;
    private RecordingLogger $logger;
    private MonetaConnection $connection;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bank = new FakeMonetaClient();
        $this->warnings = new RecordingWarningMails();
        $this->logger = new RecordingLogger();
    }

    public function testAnIncomingPaymentWithTheInvoicesSymbolAndAmountMarksItPaid(): void
    {
        $invoice = $this->issue->issue($this->input());
        $this->connect(['A1' => self::IBAN]);
        $this->bank->entries['A1'] = [$this->entry('R1', '1210.00', '2026-11-19', '20260001')];
        $this->bank->balances['A1'] = $this->balance('5000.00', '2026-11-19 12:00:00');

        $this->sync();

        self::assertSame(PaymentState::Paid, $this->stateOf($invoice));
    }

    public function testASecondPollWithNothingNewLeavesNoTrace(): void
    {
        $this->connect(['A1' => self::IBAN]);
        $this->bank->entries['A1'] = [$this->entry('R1', '1210.00', '2026-11-19', '20260001')];
        $this->bank->balances['A1'] = $this->balance('5000.00', '2026-11-19 12:00:00');
        $this->sync();
        $statements = $this->rows('bank_statement');
        $movements = $this->rows('bank_movement');
        self::assertSame(1, $movements);

        $this->sync('2026-11-20 13:00:00');

        self::assertSame($statements, $this->rows('bank_statement'));
        self::assertSame($movements, $this->rows('bank_movement'));
    }

    public function testAStableBankAnswerOnTheNextDayLeavesNoTrace(): void
    {
        $this->connect(['A1' => self::IBAN]);
        $this->bank->entries['A1'] = [$this->entry('R1', '1210.00', '2026-11-19', '20260001')];
        $this->bank->balances['A1'] = $this->balance('5000.00', '2026-11-19 12:00:00');
        $this->sync();
        $statements = $this->rows('bank_statement');

        $this->sync('2026-11-21 06:00:00');

        self::assertSame($statements, $this->rows('bank_statement'));
        self::assertSame(1, $this->rows('bank_movement'));
    }

    public function testTwoPollsOnOneDayWithALiveBalanceLeaveNoTrace(): void
    {
        $this->connect(['A1' => self::IBAN]);
        $this->bank->entries['A1'] = [$this->entry('R1', '1210.00', '2026-11-19', '20260001'), $this->entry('R2', '100.00', '2026-11-20')];
        $this->bank->liveBalances['A1'] = Money::of('5000.00', Currency::of('CZK'));
        $this->sync();
        self::assertSame(1, $this->rows('bank_statement'), 'the balance is dated today, so every entry is in the one statement');
        self::assertSame(2, $this->rows('bank_movement'));

        $this->sync('2026-11-20 13:00:00');

        self::assertSame(1, $this->rows('bank_statement'));
        self::assertSame(2, $this->rows('bank_movement'));
    }

    /**
     * From the day after the sync was switched on: on that first day the first read covers
     * 90 days and the later ones only from three days before yesterday, so an entry older
     * than that makes one more statement that day.
     */
    public function testTwoPollsOnALaterDayWithAnEntryBookedThatDayLeaveNoTrace(): void
    {
        $this->connect(['A1' => self::IBAN]);
        $this->bank->entries['A1'] = [$this->entry('R1', '1210.00', '2026-11-17', '20260001')];
        $this->bank->liveBalances['A1'] = Money::of('5000.00', Currency::of('CZK'));
        $this->sync();
        $this->bank->entries['A1'][] = $this->entry('R2', '100.00', '2026-11-21');
        $this->sync('2026-11-21 06:00:00');
        $statements = $this->rows('bank_statement');
        $movements = $this->rows('bank_movement');

        $this->sync('2026-11-21 13:00:00');

        self::assertSame($statements, $this->rows('bank_statement'), 'the window is the same all day, so the statement is the same file');
        self::assertSame($movements, $this->rows('bank_movement'));
        self::assertSame('2026-11-20', $this->account('A1')->syncedThrough()?->format('Y-m-d'), 'never past yesterday');
    }

    public function testAQuietPollAddsNoAuditEntries(): void
    {
        $this->connect(['A1' => self::IBAN]);
        $this->bank->entries['A1'] = [$this->entry('R1', '1210.00', '2026-11-19', '20260001')];
        $this->bank->liveBalances['A1'] = Money::of('5000.00', Currency::of('CZK'));
        $this->bank->expiry = new \DateTimeImmutable('2027-03-04 10:00:00', new \DateTimeZone('UTC'));
        $this->sync();
        $audit = $this->rows('audit_entry');

        $this->sync('2026-11-20 13:00:00');

        self::assertSame($audit, $this->rows('audit_entry'));
    }

    public function testTheNextDayWithALiveBalanceAddsOneStatementAndNoMovement(): void
    {
        $this->connect(['A1' => self::IBAN]);
        $this->bank->entries['A1'] = [$this->entry('R1', '1210.00', '2026-11-19', '20260001'), $this->entry('R2', '100.00', '2026-11-20')];
        $this->bank->liveBalances['A1'] = Money::of('5000.00', Currency::of('CZK'));
        $this->sync();
        $this->sync('2026-11-20 13:00:00');
        $statements = $this->rows('bank_statement');
        $movements = $this->rows('bank_movement');

        $this->sync('2026-11-21 06:00:00');
        $this->sync('2026-11-21 07:00:00');

        self::assertSame($statements + 1, $this->rows('bank_statement'), 'the checkpoint of the new day');
        self::assertSame($movements, $this->rows('bank_movement'));
    }

    public function testATokenTheBankRefusesOnIntrospectionRejectsTheConnectionAndSkipsItsAccounts(): void
    {
        $this->connect(['A1' => self::IBAN]);
        $this->bank->failure = MonetaFailure::rejected();

        $this->sync();

        self::assertSame(ConnectionState::Rejected, $this->connection()->state());
        self::assertSame([], $this->bank->reads);
        self::assertSame(['broken'], $this->warnings->sent, 'the owners hear of it in the same run');
        self::assertSame(['warning A MONETA connection is not read: {code}. {"connection":"'.$this->connection->id().'","code":"rejected"}'], $this->logger->records);
    }

    public function testARateLimitedIntrospectionStopsTheConnectionWithoutRejectingIt(): void
    {
        $this->connect(['A1' => self::IBAN]);
        $this->bank->failure = MonetaFailure::rateLimited();

        $this->sync();

        self::assertSame(ConnectionState::Active, $this->connection()->state());
        self::assertSame([], $this->bank->reads);
        self::assertSame(['warning MONETA limits the requests; the token of a connection is not checked now. {"connection":"'.$this->connection->id().'"}'], $this->logger->records);
    }

    public function testAMailAboutABrokenTokenThatReachedNoOneIsTriedOnTheNextRun(): void
    {
        $this->connect(['A1' => self::IBAN]);
        $this->bank->failure = MonetaFailure::rejected();
        $this->warnings->reaches = false;
        $this->sync();
        self::assertSame(['broken'], $this->warnings->sent);

        $this->warnings->reaches = true;
        $this->sync('2026-11-20 13:00:00');
        $this->sync('2026-11-20 14:00:00');

        self::assertSame(['broken', 'broken'], $this->warnings->sent);
        self::assertSame(1, $this->bank->introspections, 'a rejected connection is not asked again');
    }

    public function testAPendingEntryBookedLaterIsRecordedOnce(): void
    {
        $this->connect(['A1' => self::IBAN]);
        $this->bank->entries['A1'] = [$this->entry('R1', '100.00', '2026-11-18')];
        $this->sync();
        self::assertSame(1, $this->rows('bank_movement'));

        $this->bank->entries['A1'] = [$this->entry('R1', '100.00', '2026-11-18'), $this->entry('R2', '250.00', '2026-11-18')];
        $this->sync('2026-11-20 13:00:00');
        $this->sync('2026-11-20 14:00:00');

        self::assertSame(2, $this->rows('bank_movement'));
        self::assertSame(1, Scalars::int($this->em->getConnection()->fetchOne("SELECT COUNT(*) FROM bank_movement WHERE bank_reference = 'R2'")));
    }

    public function testTheClosingBalanceBecomesTheCheckpointOfItsDay(): void
    {
        $this->connect(['A1' => self::IBAN]);
        $this->bank->entries['A1'] = [$this->entry('R1', '100.00', '2026-11-19')];
        $this->bank->balances['A1'] = $this->balance('5000.00', '2026-11-19 12:00:00');

        $this->sync();

        $rows = $this->em->getConnection()->fetchAllAssociative('SELECT amount_minor, balance_on FROM cash_flow_checkpoint');
        self::assertCount(1, $rows);
        self::assertSame(500000, Scalars::int($rows[0]['amount_minor']));
        self::assertSame('2026-11-19', Scalars::text($rows[0]['balance_on']));
    }

    public function testWithoutABalanceDateTheCheckpointIsYesterdayAndTodaysEntriesGoInASecondStatement(): void
    {
        $this->connect(['A1' => self::IBAN]);
        $this->bank->entries['A1'] = [$this->entry('R1', '100.00', '2026-11-19'), $this->entry('R2', '200.00', '2026-11-20')];
        $this->bank->balances['A1'] = new MonetaBalance(Money::of('5000.00', Currency::of('CZK')), null);

        $this->sync();

        $rows = $this->em->getConnection()->fetchAllAssociative('SELECT closing_minor, period_from, period_to, entry_count FROM bank_statement ORDER BY period_to');
        self::assertCount(2, $rows);
        self::assertSame(500000, Scalars::int($rows[0]['closing_minor']));
        self::assertSame('2026-08-22', Scalars::text($rows[0]['period_from']));
        self::assertSame('2026-11-19', Scalars::text($rows[0]['period_to']));
        self::assertSame(1, Scalars::int($rows[0]['entry_count']));
        self::assertNull($rows[1]['closing_minor']);
        self::assertSame('2026-11-20', Scalars::text($rows[1]['period_from']));
        self::assertSame('2026-11-20', Scalars::text($rows[1]['period_to']));
        self::assertSame(1, Scalars::int($rows[1]['entry_count']));
        self::assertSame('2026-11-19', Scalars::text($this->em->getConnection()->fetchOne('SELECT balance_on FROM cash_flow_checkpoint')));
    }

    public function testTheBalanceDayIsTheCalendarDayInTheInstanceZone(): void
    {
        $zone = new \DateTimeZone('Europe/Prague');
        $balance = $this->balance('5000.00', '2026-11-19 23:30:00');
        $account = new MonetaAccount(new MonetaConnection('Main', 'sealed', null, 'user-1', new \DateTimeImmutable(self::NOON)), 'A1', self::IBAN, Currency::of('CZK'), null, null);
        $today = new \DateTimeImmutable('2026-11-20', $zone);

        $built = StatementBuilder::build($account, [$this->entry('R1', '100.00', '2026-11-19')], $balance, new \DateTimeImmutable('2026-11-10', $zone), $today);

        self::assertCount(1, $built);
        self::assertSame('2026-11-20', $built[0][0]->to?->format('Y-m-d'));
        self::assertSame('moneta-A1.json', $built[0][1]->name);
    }

    public function testTheWindowOverlapsThreeDays(): void
    {
        $this->connect(['A1' => self::IBAN]);
        $this->sync();

        $this->sync('2026-11-21 12:00:00');

        self::assertSame(['A1', '2026-11-16', '2026-11-21'], $this->bank->reads[1]);
    }

    public function testTheFirstRunReachesNinetyDaysBack(): void
    {
        $this->connect(['A1' => self::IBAN]);

        $this->sync();

        self::assertSame([['A1', '2026-08-22', '2026-11-20']], $this->bank->reads);
    }

    public function testNarrLimitsTheHistoryAndRetries(): void
    {
        $this->connect(['A1' => self::IBAN]);
        $this->bank->oldestAllowed = new \DateTimeImmutable('2026-10-01');
        $this->bank->entries['A1'] = [$this->entry('R1', '100.00', '2026-11-18')];

        $this->sync();

        self::assertSame([['A1', '2026-08-22', '2026-11-20'], ['A1', '2026-10-01', '2026-11-20']], $this->bank->reads);
        $account = $this->account('A1');
        self::assertSame('2026-10-01', $account->firstDay()?->format('Y-m-d'));
        self::assertNull($account->lastError());
        self::assertSame(1, $this->rows('bank_movement'));
        self::assertSame(['info MONETA limits the history of an account; it is read from {day}. {"account":"'.$account->id().'","day":"2026-10-01"}'], $this->logger->records);
    }

    public function testNarrWithoutADayLimitsTheHistoryToEightyNineDays(): void
    {
        $this->connect(['A1' => self::IBAN]);
        $this->bank->entryFailures['A1'] = MonetaFailure::historyNeedsApproval(null);

        $this->sync();

        self::assertSame(['A1', '2026-08-23', '2026-11-20'], $this->bank->reads[1]);
        self::assertSame('2026-08-23', $this->account('A1')->firstDay()?->format('Y-m-d'));
    }

    public function testOneFailingAccountLeavesTheOthersSynced(): void
    {
        FirmAccounts::add($this->em, self::COUNTER_IBAN);
        $this->em->flush();
        $this->connect(['B1' => self::COUNTER_IBAN, 'A1' => self::IBAN]);
        $this->bank->entryFailures['B1'] = MonetaFailure::unavailable();
        $this->bank->entries['A1'] = [$this->entry('R1', '100.00', '2026-11-19')];

        $this->sync();

        $failed = $this->account('B1');
        self::assertSame('unavailable: MONETA cannot be reached.', $failed->lastError());
        self::assertSame(['warning A MONETA account could not be read: {code}. {"account":"'.$failed->id().'","code":"unavailable"}'], $this->logger->records);
        self::assertNull($failed->syncedThrough());
        $synced = $this->account('A1');
        self::assertNull($synced->lastError());
        self::assertSame('2026-11-19', $synced->syncedThrough()?->format('Y-m-d'));
        self::assertSame(1, $this->rows('bank_movement'));
        self::assertSame(ConnectionState::Active, $this->connection()->state());
    }

    public function testA401RejectsTheConnectionAndSkipsItsAccounts(): void
    {
        FirmAccounts::add($this->em, self::COUNTER_IBAN);
        $this->em->flush();
        $this->connect(['B1' => self::COUNTER_IBAN, 'A1' => self::IBAN]);
        $this->bank->entryFailures['B1'] = MonetaFailure::rejected();
        $this->bank->entryFailures['A1'] = MonetaFailure::rejected();

        $this->sync();

        self::assertCount(1, $this->bank->reads);
        self::assertSame(ConnectionState::Rejected, $this->connection()->state());
        self::assertStringStartsWith('rejected', (string) $this->connection()->lastError());
        $this->sync('2026-11-20 13:00:00');
        self::assertCount(1, $this->bank->reads, 'a rejected connection is not read again');
    }

    public function testATokenReplacedDuringTheRunIsNotRejectedByIt(): void
    {
        $this->connect(['A1' => self::IBAN]);
        $this->bank->entryFailures['A1'] = MonetaFailure::rejected();
        $this->bank->whileReading = function (): void {
            // Another request replaces the token while this run still holds the old one.
            $this->em->getConnection()->executeStatement('UPDATE moneta_connection SET token_sealed = ? WHERE id = ?', [self::getContainer()->get(Sealer::class)->seal('new-token-value-9876543210'), $this->connection->id()]);
        };

        $this->sync();

        self::assertSame(ConnectionState::Active, $this->connection()->state());
        self::assertNull($this->connection()->lastError());
        self::assertSame([], $this->warnings->sent);
        self::assertSame([], $this->logger->records, 'the run speaks for a token that is gone');
    }

    public function testAFailureAfterTheTokenWasReplacedIsNotWrittenToTheAccount(): void
    {
        $this->connect(['A1' => self::IBAN]);
        $this->bank->entryFailures['A1'] = MonetaFailure::unavailable();
        $this->bank->whileReading = function (): void {
            $this->em->getConnection()->executeStatement('UPDATE moneta_connection SET token_sealed = ? WHERE id = ?', [self::getContainer()->get(Sealer::class)->seal('new-token-value-9876543210'), $this->connection->id()]);
        };

        $this->sync();

        $account = $this->account('A1');
        self::assertNull($account->lastError());
        self::assertNull($account->lastPolledAt());
    }

    public function testAStatementBankingRefusesIsRecordedOnTheAccount(): void
    {
        $this->connect(['A1' => self::IBAN]);
        $this->bank->entries['A1'] = [$this->entry('R1', '100.00', '2026-11-19')];
        $this->bank->whileReading = function (): void {
            // The firm account is archived while the run reads it.
            FirmAccounts::archiveAll($this->em);
            $this->em->flush();
        };

        $this->sync();

        $account = $this->account('A1');
        self::assertSame('refused: The statement is not of an active bank account of the firm.', $account->lastError());
        self::assertNull($account->syncedThrough());
        self::assertSame(0, $this->rows('bank_movement'));
        self::assertSame(ConnectionState::Active, $this->connection()->state());
    }

    public function testATokenReplacedDuringTheRunReadsNoFurtherAccountWithTheOldOne(): void
    {
        FirmAccounts::add($this->em, self::COUNTER_IBAN);
        $this->connect(['A1' => self::IBAN, 'B1' => self::COUNTER_IBAN]);
        $this->bank->whileReading = function (): void {
            $this->em->getConnection()->executeStatement('UPDATE moneta_connection SET token_sealed = ? WHERE id = ?', [self::getContainer()->get(Sealer::class)->seal('new-token-value-9876543210'), $this->connection->id()]);
        };

        $this->sync();

        self::assertCount(1, $this->bank->reads);
    }

    public function testAnAccountDisconnectedDuringTheRunIsNotWritten(): void
    {
        $this->connect(['A1' => self::IBAN]);
        $this->bank->entryFailures['A1'] = MonetaFailure::unavailable();
        $this->bank->whileReading = function (): void {
            $this->em->getConnection()->executeStatement('DELETE FROM moneta_account');
            $this->em->getConnection()->executeStatement('DELETE FROM moneta_connection');
        };

        $this->sync();

        self::assertSame(0, $this->rows('moneta_account'));
        self::assertSame(0, $this->rows('moneta_connection'));
    }

    public function testA429StopsTheConnectionUntilTheNextHour(): void
    {
        FirmAccounts::add($this->em, self::COUNTER_IBAN);
        $this->em->flush();
        $this->connect(['B1' => self::COUNTER_IBAN, 'A1' => self::IBAN]);
        $this->bank->entryFailures['B1'] = MonetaFailure::rateLimited();
        $this->bank->entryFailures['A1'] = MonetaFailure::rateLimited();

        $this->sync();

        self::assertCount(1, $this->bank->reads);
        self::assertSame(ConnectionState::Active, $this->connection()->state());
        self::assertNull($this->account('A1')->lastError());
        self::assertSame(['info MONETA limits the requests; the connection is read again next hour. {"connection":"'.$this->connection->id().'"}'], $this->logger->records);

        $this->bank->entryFailures = [];
        $this->bank->entries['A1'] = [$this->entry('R1', '100.00', '2026-11-19')];
        $this->sync('2026-11-20 13:00:00');

        self::assertSame(1, $this->rows('bank_movement'));
        self::assertSame('2026-11-19', $this->account('A1')->syncedThrough()?->format('Y-m-d'));
    }

    public function testAnAccountWhoseFirmAccountWasArchivedIsSkipped(): void
    {
        $this->connect(['A1' => self::IBAN]);
        FirmAccounts::archiveAll($this->em);
        $this->em->flush();

        $this->sync();

        self::assertSame([], $this->bank->reads);
        self::assertSame(0, $this->rows('bank_statement'));
    }

    public function testAnAccountWithTheSyncOffOrUnseenIsNotRead(): void
    {
        FirmAccounts::add($this->em, self::COUNTER_IBAN);
        $this->em->flush();
        $this->connect(['B1' => self::COUNTER_IBAN, 'A1' => self::IBAN]);
        $this->account('B1')->disableSync();
        $this->account('A1')->markUnseen();
        $this->em->flush();

        $this->sync();

        self::assertSame([], $this->bank->reads);
    }

    public function testAnAccountThatIsNotReadDoesNotStopTheNextOne(): void
    {
        FirmAccounts::add($this->em, self::COUNTER_IBAN);
        $this->em->flush();
        // Ordered by IBAN, B1 comes first.
        $this->connect(['B1' => self::COUNTER_IBAN, 'A1' => self::IBAN]);
        $this->account('B1')->disableSync();
        $this->em->flush();

        $this->sync();

        self::assertSame([['A1', '2026-08-22', '2026-11-20']], $this->bank->reads);
    }

    public function testAnAccountWithoutAFirstDayReadsNinetyDaysBack(): void
    {
        $this->connect(['A1' => self::IBAN]);
        $this->em->getConnection()->executeStatement('UPDATE moneta_account SET first_day = NULL');
        $this->em->clear();

        $this->sync();

        self::assertSame([['A1', '2026-08-22', '2026-11-20']], $this->bank->reads);
    }

    public function testATokenThatNoKeyOpensMarksTheConnectionFailing(): void
    {
        $this->connect(['A1' => self::IBAN], sealed: 'not-a-sealed-value');

        $this->sync();

        self::assertSame(ConnectionState::Rejected, $this->connection()->state());
        self::assertStringStartsWith('sealing', (string) $this->connection()->lastError());
        self::assertSame([], $this->bank->reads);
        self::assertSame(0, $this->bank->introspections);
    }

    public function testExpiryIsCheckedOncePerDay(): void
    {
        $this->connect(['A1' => self::IBAN]);
        $this->bank->expiry = new \DateTimeImmutable('2027-03-04 10:00:00');

        $this->sync();
        $this->sync('2026-11-20 13:00:00');
        self::assertSame(1, $this->bank->introspections);
        self::assertSame('2027-03-04', $this->connection()->expiresAt()?->format('Y-m-d'));

        $this->sync('2026-11-21 12:00:00');
        self::assertSame(2, $this->bank->introspections);
    }

    public function testAPastExpiryExpiresTheConnection(): void
    {
        $this->connect(['A1' => self::IBAN]);
        $this->bank->expiry = new \DateTimeImmutable('2026-11-19 10:00:00');

        $this->sync();

        self::assertSame(ConnectionState::Expired, $this->connection()->state());
        self::assertSame([], $this->bank->reads);
        self::assertSame(['warning A MONETA token has expired. {"connection":"'.$this->connection->id().'"}'], $this->logger->records);
    }

    public function testATokenThatExpiresAtTheInstantOfTheRunHasExpired(): void
    {
        $this->connect(['A1' => self::IBAN]);
        $this->bank->expiry = new \DateTimeImmutable(self::NOON, new \DateTimeZone('UTC'));

        $this->sync();

        self::assertSame(ConnectionState::Expired, $this->connection()->state());
        self::assertSame([], $this->bank->reads);
    }

    public function testANewExpiryFromTheBankReplacesTheStoredOne(): void
    {
        $this->connect(['A1' => self::IBAN], expires: '2027-01-01 00:00:00');
        $this->bank->expiry = new \DateTimeImmutable('2027-03-04 10:00:00');

        $this->sync();

        self::assertSame('2027-03-04', $this->connection()->expiresAt()?->format('Y-m-d'));
    }

    public function testATokenThatExpiresSoonIsWarnedOnceAcrossRuns(): void
    {
        $this->connect(['A1' => self::IBAN], expires: '2026-11-30 10:00:00');
        $this->bank->expiry = new \DateTimeImmutable('2026-11-30 10:00:00');

        $this->sync();
        $this->sync('2026-11-20 13:00:00');
        $this->sync('2026-11-21 13:00:00');

        self::assertSame(['expiring:10'], $this->warnings->sent);
    }

    public function testARejectedTokenIsMailedOnceAcrossRuns(): void
    {
        $this->connect(['A1' => self::IBAN]);
        $this->bank->failure = MonetaFailure::rejected();

        $this->sync();
        $this->sync('2026-11-20 13:00:00');

        self::assertSame(['broken'], $this->warnings->sent);
    }

    public function testAnExpiredTokenIsMailedAsBroken(): void
    {
        $this->connect(['A1' => self::IBAN], expires: '2026-11-19 10:00:00');
        $this->bank->expiry = new \DateTimeImmutable('2026-11-19 10:00:00');

        $this->sync();

        self::assertSame(ConnectionState::Expired, $this->connection()->state());
        self::assertSame(['broken'], $this->warnings->sent);
    }

    public function testAFailingWarningDoesNotStopTheRead(): void
    {
        $this->connect(['A1' => self::IBAN], expires: '2026-11-30 10:00:00');
        $this->bank->expiry = new \DateTimeImmutable('2026-11-30 10:00:00');
        $this->bank->entries['A1'] = [$this->entry('R1', '1210.00', '2026-11-19', '20260001')];
        $this->bank->balances['A1'] = $this->balance('5000.00', '2026-11-19 12:00:00');
        $this->warnings = new RecordingWarningMails(throws: true);

        $this->sync();

        self::assertSame(1, $this->rows('bank_movement'));
        self::assertSame(['error The warning about a MONETA connection failed with {class}. {"connection":"'.$this->connection->id().'","class":"RuntimeException"}'], $this->logger->records);
    }

    public function testAnUnknownExpiryKeepsTheStoredOne(): void
    {
        $this->connect(['A1' => self::IBAN], expires: '2027-01-01 00:00:00');
        $this->bank->expiry = null;

        $this->sync();

        self::assertSame('2027-01-01', $this->connection()->expiresAt()?->format('Y-m-d'));
        self::assertNotNull($this->connection()->lastCheckedAt());
    }

    public function testMovementsCarryTheBankApiProvenance(): void
    {
        $this->connect(['A1' => self::IBAN]);
        $this->bank->entries['A1'] = [$this->entry('R1', '100.00', '2026-11-19')];

        $this->sync();

        $row = $this->em->getConnection()->fetchAssociative('SELECT channel, source_id, trust, trust_basis FROM bank_movement');
        self::assertIsArray($row);
        self::assertSame(['api', 'moneta', 'verified', 'bank-api'], [$row['channel'], $row['source_id'], $row['trust'], $row['trust_basis']]);
    }

    public function testTheTokenIsNeverInAnErrorOfTheAccount(): void
    {
        $this->connect(['A1' => self::IBAN]);
        $this->bank->entryFailures['A1'] = MonetaFailure::unexpected('Something unexpected happened.');

        $this->sync();

        self::assertStringNotContainsString(self::TOKEN, (string) $this->account('A1')->lastError());
        self::assertSame([self::TOKEN, self::TOKEN], array_slice($this->bank->tokens, 0, 2));
    }

    /**
     * @param array<string, string> $accounts the IBAN by MONETA account id
     */
    private function connect(array $accounts, ?string $sealed = null, ?string $expires = null): void
    {
        $container = self::getContainer();
        $connection = new MonetaConnection(
            'Main',
            $sealed ?? $container->get(Sealer::class)->seal(self::TOKEN),
            null === $expires ? null : new \DateTimeImmutable($expires),
            'user-1',
            new \DateTimeImmutable(self::NOON),
        );
        $container->get(MonetaConnections::class)->add($connection);
        foreach ($accounts as $monetaId => $iban) {
            $account = new MonetaAccount($connection, $monetaId, $iban, Currency::of('CZK'), 'Business account', 'Example Firm s.r.o.');
            $account->enableSync(new \DateTimeImmutable('2026-11-20'));
            $container->get(MonetaAccounts::class)->add($account);
        }
        $this->em->flush();
        $this->connection = $connection;
    }

    private function sync(string $at = self::NOON): void
    {
        $now = new \DateTimeImmutable($at, new \DateTimeZone('UTC'));
        $this->bank->at = $now;
        Clock::set(new MockClock($at, 'UTC'));
        $container = self::getContainer();
        $sync = new SyncMonetaAccounts(
            $container->get(MonetaConnections::class),
            $container->get(MonetaAccounts::class),
            $this->bank,
            $container->get(Sealer::class),
            $container->get(StatementIntake::class),
            $container->get(FirmBankAccounts::class),
            $container->get(InstanceClock::class),
            $container->get(TransactionalWork::class),
            new ExpiryWarnings($this->warnings, $container->get(TransactionalWork::class)),
            $this->logger,
        );

        $sync->syncAll($now);

        foreach ($this->logger->records as $record) {
            self::assertStringNotContainsString(self::TOKEN, $record);
        }
    }

    private function connection(): MonetaConnection
    {
        $this->em->clear();

        return self::getContainer()->get(MonetaConnections::class)->get($this->connection->id());
    }

    private function account(string $monetaId): MonetaAccount
    {
        foreach (self::getContainer()->get(MonetaAccounts::class)->ofConnection($this->connection->id()) as $account) {
            if ($account->monetaId() === $monetaId) {
                $this->em->refresh($account);

                return $account;
            }
        }
        self::fail('No such account.');
    }

    private function entry(string $reference, string $amount, string $bookedOn, ?string $variableSymbol = null): MonetaEntry
    {
        return new MonetaEntry($reference, MovementDirection::Incoming, Money::of($amount, Currency::of('CZK')), new \DateTimeImmutable($bookedOn), 'Example Customer a.s.', '123456789/0800', null, $variableSymbol, null, null, null);
    }

    private function balance(string $amount, string $on): MonetaBalance
    {
        return new MonetaBalance(Money::of($amount, Currency::of('CZK')), new \DateTimeImmutable($on, new \DateTimeZone('UTC')));
    }

    private function rows(string $table): int
    {
        return Scalars::int($this->em->getConnection()->fetchOne('SELECT COUNT(*) FROM '.$table));
    }
}
