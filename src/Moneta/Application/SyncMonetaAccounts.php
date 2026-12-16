<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Moneta\Application;

use Foresi\Banking\Contract\MovementProvenance;
use Foresi\Banking\Contract\StatementIntake;
use Foresi\Banking\Contract\StatementRefused;
use Foresi\Instance\Application\InstanceClock;
use Foresi\Moneta\Application\Api\MonetaEntry;
use Foresi\Moneta\Domain\ConnectionState;
use Foresi\Moneta\Domain\MonetaAccount;
use Foresi\Moneta\Domain\MonetaConnection;
use Foresi\Party\Application\FirmBankAccounts;
use Foresi\Shared\Application\Sealer;
use Foresi\Shared\Application\SealerUnavailable;
use Foresi\Shared\Application\TransactionalWork;
use Psr\Log\LoggerInterface;

/**
 * Reads the booked movements and the closing balance of every account that is
 * switched on, for each active connection, and hands them to Banking as statements
 * of the bank API. Accounts are independent: one that fails does not stop the
 * others. A bank error is recorded on the account or the connection and never
 * thrown, so the hour is not tried again at once; only a failure of Foresi itself
 * is thrown. The token is opened for the run and is never in a log, an error or a
 * message.
 */
final readonly class SyncMonetaAccounts
{
    public const string SOURCE = 'moneta';

    /** The days before the last synced one that are read again, for movements the bank books with an earlier day. */
    private const int OVERLAP_DAYS = 3;
    private const int HISTORY_DAYS = 90;

    public function __construct(
        private MonetaConnections $connections,
        private MonetaAccounts $accounts,
        private MonetaClient $client,
        private Sealer $sealer,
        private StatementIntake $intake,
        private FirmBankAccounts $firmAccounts,
        private InstanceClock $instanceClock,
        private TransactionalWork $transaction,
        private ExpiryWarnings $warnings,
        private LoggerInterface $logger,
    ) {
    }

    public function syncAll(\DateTimeImmutable $now): void
    {
        $now = $now->setTimezone(new \DateTimeZone('UTC'));
        $zone = $this->instanceClock->timezone();
        $today = $now->setTimezone($zone)->setTime(0, 0);

        foreach ($this->connections->all() as $connection) {
            if (ConnectionState::Active === $connection->state()) {
                $this->syncConnection($connection, $now, $today, $zone);
            } else {
                // A mail about a token that stopped working which could not go out is tried again.
                $this->warn($connection, $today);
            }
        }
    }

    /**
     * Reads one account and records what it has not recorded yet.
     *
     * @param string             $sealed the sealed token the run opened
     * @param \DateTimeImmutable $today  midnight of today in the zone of the instance
     * @param \DateTimeImmutable $now    the instant of the run, in UTC
     *
     * @throws MonetaFailure    what the bank answered, for the caller to place
     * @throws StatementRefused when Banking does not take the statement
     */
    private function syncAccount(MonetaAccount $account, #[\SensitiveParameter] string $token, string $sealed, \DateTimeImmutable $today, \DateTimeImmutable $now): void
    {
        $todayDay = StatementBuilder::day($today);

        [$entries, $from] = $this->read($account, $token, $sealed, $todayDay);
        $balance = $this->client->balance($token, $account->monetaId());

        try {
            $statements = StatementBuilder::build($account, $entries, $balance, $from, $today);
        } catch (\InvalidArgumentException) {
            throw MonetaFailure::unexpected('MONETA sent entries or a balance that do not make a statement.');
        }
        foreach ($statements as [$statement, $file]) {
            $this->intake->submit($statement, MovementProvenance::bankApi(self::SOURCE), $file);
        }

        // Never past yesterday: today can still bring entries, and the window
        // (from three days before the mark to today) then stays the same all day,
        // so a later poll of the day with nothing new is the same file and leaves no trace.
        $through = $todayDay->modify('-1 day');
        $this->onAccount($account, $sealed, static function (MonetaAccount $current) use ($through, $now): void {
            $current->synced($through, $now);
        });
    }

    /**
     * The booked entries of the window of the account; when the bank does not let the token
     * read that far back, the history is limited and the shorter window is read once more.
     *
     * @return array{list<MonetaEntry>, \DateTimeImmutable} the entries and the first day of the window
     */
    private function read(MonetaAccount $account, #[\SensitiveParameter] string $token, string $sealed, \DateTimeImmutable $todayDay): array
    {
        $from = $this->windowStart($account, $todayDay);
        try {
            return [$this->client->bookedEntries($token, $account->monetaId(), $from, $todayDay), $from];
        } catch (MonetaFailure $failure) {
            if (MonetaFailure::HISTORY_NEEDS_APPROVAL !== $failure->code()) {
                throw $failure;
            }
            $oldest = $failure->oldestAllowed();
            $limit = $oldest instanceof \DateTimeImmutable ? StatementBuilder::day($oldest) : $todayDay->modify('-'.(self::HISTORY_DAYS - 1).' days');
            $this->onAccount($account, $sealed, static function (MonetaAccount $current) use ($limit): void {
                $current->limitHistory($limit);
            });
            $this->logger->info('MONETA limits the history of an account; it is read from {day}.', ['account' => $account->id(), 'day' => $limit->format('Y-m-d')]);
        }
        $from = $this->windowStart($account, $todayDay);

        return [$this->client->bookedEntries($token, $account->monetaId(), $from, $todayDay), $from];
    }

    private function syncConnection(MonetaConnection $connection, \DateTimeImmutable $now, \DateTimeImmutable $today, \DateTimeZone $zone): void
    {
        $sealed = $connection->sealedToken();
        try {
            $token = $this->sealer->open($sealed);
        } catch (SealerUnavailable) {
            $this->reject($connection, $sealed, 'sealing', 'No key opens the stored token.', $now, $today);

            return;
        }

        if (!$this->introspect($connection, $token, $sealed, $now, $today, $zone)) {
            return;
        }
        $this->warn($connection, $today);

        foreach ($this->accounts->ofConnection($connection->id()) as $account) {
            if (!$this->isRead($account)) {
                continue;
            }
            // A token replaced or a connection disconnected meanwhile ends the run of it.
            if (!$this->transaction->run(fn (): bool => $this->current($connection->id(), $sealed) instanceof MonetaConnection)) {
                return;
            }
            try {
                $this->syncAccount($account, $token, $sealed, $today, $now);
            } catch (MonetaFailure $failure) {
                if (MonetaFailure::REJECTED === $failure->code()) {
                    $this->reject($connection, $sealed, $failure->code(), $failure->getMessage(), $now, $today);

                    return;
                }
                if (MonetaFailure::RATE_LIMITED === $failure->code()) {
                    $this->logger->info('MONETA limits the requests; the connection is read again next hour.', ['connection' => $connection->id()]);

                    return;
                }
                $this->fail($account, $sealed, $failure->code(), $failure->getMessage(), $now);
            } catch (StatementRefused $refused) {
                $this->fail($account, $sealed, 'refused', $refused->getMessage(), $now);
            }
        }
    }

    /**
     * Asks the bank for the expiry of the token, at most once a day.
     *
     * @return bool whether the connection is read on
     */
    private function introspect(MonetaConnection $connection, #[\SensitiveParameter] string $token, string $sealed, \DateTimeImmutable $now, \DateTimeImmutable $today, \DateTimeZone $zone): bool
    {
        $last = $connection->lastCheckedAt();
        $checkedToday = $last instanceof \DateTimeImmutable
            && new \DateTimeImmutable($last->format('Y-m-d H:i:s'), new \DateTimeZone('UTC'))->setTimezone($zone)->format('Y-m-d') >= $today->format('Y-m-d');

        if (!$checkedToday) {
            try {
                $expiry = $this->client->expiry($token);
            } catch (MonetaFailure $failure) {
                if (MonetaFailure::REJECTED === $failure->code()) {
                    $this->reject($connection, $sealed, $failure->code(), $failure->getMessage(), $now, $today);

                    return false;
                }

                if (MonetaFailure::RATE_LIMITED === $failure->code()) {
                    $this->logger->warning('MONETA limits the requests; the token of a connection is not checked now.', ['connection' => $connection->id()]);

                    return false;
                }

                return true;
            }
            $written = $this->onConnection($connection, $sealed, static function (MonetaConnection $current) use ($expiry, $now): void {
                $current->checked($expiry ?? $current->expiresAt(), $now);
            });
            if (!$written) {
                return false;
            }
        }

        $expires = $connection->expiresAt();
        // Stored as the wall clock of UTC, whatever zone the reader gives it.
        if ($expires instanceof \DateTimeImmutable && new \DateTimeImmutable($expires->format('Y-m-d H:i:s'), new \DateTimeZone('UTC')) <= $now) {
            $written = $this->onConnection($connection, $sealed, static function (MonetaConnection $current) use ($now): void {
                $current->expire($now);
            });
            if (!$written) {
                return false;
            }
            $this->logger->warning('A MONETA token has expired.', ['connection' => $connection->id()]);
            $this->warn($connection, $today);

            return false;
        }

        return true;
    }

    /**
     * Whether the account is read: seen by the token, switched on, and an active account of the firm.
     */
    private function isRead(MonetaAccount $account): bool
    {
        if ($account->isUnseen() || !$account->isSyncEnabled()) {
            return false;
        }
        $firm = $this->firmAccounts->ofIban($account->iban());

        return $firm instanceof \Foresi\Party\Domain\FirmBankAccount && !$firm->isArchived();
    }

    private function windowStart(MonetaAccount $account, \DateTimeImmutable $today): \DateTimeImmutable
    {
        $first = StatementBuilder::day($account->firstDay() ?? $today->modify('-'.self::HISTORY_DAYS.' days'));
        $through = $account->syncedThrough();
        if (!$through instanceof \DateTimeImmutable) {
            return min($first, $today);
        }

        return min(max($first, StatementBuilder::day($through)->modify('-'.self::OVERLAP_DAYS.' days')), $today);
    }

    private function reject(MonetaConnection $connection, string $sealed, string $code, string $message, \DateTimeImmutable $now, \DateTimeImmutable $today): void
    {
        $written = $this->onConnection($connection, $sealed, static function (MonetaConnection $current) use ($code, $message, $now): void {
            $current->reject($code, $message, $now);
        });
        if (!$written) {
            return;
        }
        $this->logger->warning('A MONETA connection is not read: {code}.', ['connection' => $connection->id(), 'code' => $code]);
        $this->warn($connection, $today);
    }

    /**
     * Mails the owners what is due about the token. A failure of the warning is logged and
     * never stops the read.
     */
    private function warn(MonetaConnection $connection, \DateTimeImmutable $today): void
    {
        try {
            $this->warnings->send($connection, $today);
        } catch (\Throwable $e) {
            $this->logger->error('The warning about a MONETA connection failed with {class}.', ['connection' => $connection->id(), 'class' => $e::class]);
        }
    }

    private function fail(MonetaAccount $account, string $sealed, string $code, string $message, \DateTimeImmutable $now): void
    {
        $this->onAccount($account, $sealed, static function (MonetaAccount $current) use ($code, $message, $now): void {
            $current->failed($code, $message, $now);
        });
        $this->logger->warning('A MONETA account could not be read: {code}.', ['account' => $account->id(), 'code' => $code]);
    }

    /**
     * Writes to the connection as it is stored now, in a transaction: not when it was disconnected
     * or its token was replaced since the run opened it, as the run then speaks for a token that
     * is gone.
     *
     * @param \Closure(MonetaConnection): void $write
     *
     * @return bool whether it was written
     */
    private function onConnection(MonetaConnection $connection, string $sealed, \Closure $write): bool
    {
        return $this->transaction->run(function () use ($connection, $sealed, $write): bool {
            $current = $this->current($connection->id(), $sealed);
            if (!$current instanceof MonetaConnection) {
                return false;
            }
            $write($current);

            return true;
        });
    }

    /**
     * Writes to the account as it is stored now, in a transaction, under the same rule as
     * onConnection(); not when the account is gone.
     *
     * @param \Closure(MonetaAccount): void $write
     */
    private function onAccount(MonetaAccount $account, string $sealed, \Closure $write): void
    {
        $this->transaction->run(function () use ($account, $sealed, $write): void {
            if (!$this->current($account->connection()->id(), $sealed) instanceof MonetaConnection) {
                return;
            }
            $current = $this->accounts->current($account->id());
            if ($current instanceof MonetaAccount) {
                $write($current);
            }
        });
    }

    /**
     * The connection as it is stored now, when it still holds the token the run opened.
     */
    private function current(string $id, string $sealed): ?MonetaConnection
    {
        $current = $this->connections->current($id);

        return $current instanceof MonetaConnection && hash_equals($current->sealedToken(), $sealed) ? $current : null;
    }
}
