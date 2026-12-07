<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Moneta\Application;

use Foresi\Moneta\Domain\ConnectionState;
use Foresi\Moneta\Domain\MonetaConnection;
use Foresi\Shared\Application\TransactionalWork;

/**
 * Warns the owners by mail 14 and 3 days before a token expires, and once when it stops
 * working. Each warning goes out once: the connection remembers which ones did, a later
 * expiry makes the 14 and 3 day ones due again, and a new token the broken one. A mail
 * that did not reach anyone is not counted, so the next run tries it again.
 */
final readonly class ExpiryWarnings
{
    public const int FIRST_WARNING_DAYS = 14;
    public const int SECOND_WARNING_DAYS = 3;

    public function __construct(
        private WarningMails $mails,
        private TransactionalWork $transaction,
    ) {
    }

    /**
     * The warning an active connection is owed today: 14 or 3, or null for none. The 3 day one
     * comes first, so a token met for the first time 2 days before it expires is warned once.
     *
     * @param \DateTimeImmutable $today midnight of today in the zone of the instance
     */
    public function due(MonetaConnection $connection, \DateTimeImmutable $today): ?int
    {
        $days = self::daysLeft($connection, $today);
        if (null === $days || ConnectionState::Active !== $connection->state() || $days < 0) {
            return null;
        }
        if ($days <= self::SECOND_WARNING_DAYS && !$connection->warningSent(self::SECOND_WARNING_DAYS)) {
            return self::SECOND_WARNING_DAYS;
        }
        if ($days <= self::FIRST_WARNING_DAYS && !$connection->warningSent(self::FIRST_WARNING_DAYS) && !$connection->warningSent(self::SECOND_WARNING_DAYS)) {
            return self::FIRST_WARNING_DAYS;
        }

        return null;
    }

    /**
     * Mails what is due and remembers it; for a connection that stopped working, the one mail
     * about that.
     *
     * @param \DateTimeImmutable $today midnight of today in the zone of the instance
     */
    public function send(MonetaConnection $connection, \DateTimeImmutable $today): void
    {
        if (ConnectionState::Active !== $connection->state()) {
            if (!$connection->brokenWarningSent() && $this->mails->broken($connection)) {
                $this->transaction->run(static function () use ($connection): void {
                    $connection->markBrokenWarningSent();
                });
            }

            return;
        }
        $due = $this->due($connection, $today);
        if (null === $due || !$this->mails->expiring($connection, self::daysLeft($connection, $today) ?? $due)) {
            return;
        }
        $this->transaction->run(static function () use ($connection, $due): void {
            $connection->markWarningSent($due);
            // The warning of 3 days makes the one of 14 void: it is not sent after it.
            if (self::SECOND_WARNING_DAYS === $due) {
                $connection->markWarningSent(self::FIRST_WARNING_DAYS);
            }
        });
    }

    /**
     * The whole days from today to the day the token expires, in the zone of today; negative
     * after it. Null for a token that does not expire.
     *
     * @param \DateTimeImmutable $today midnight of today in the zone of the instance
     */
    public static function daysLeft(MonetaConnection $connection, \DateTimeImmutable $today): ?int
    {
        $expires = $connection->expiresAt();
        if (!$expires instanceof \DateTimeImmutable) {
            return null;
        }
        // Stored as the wall clock of UTC, whatever zone the reader gives it.
        $day = new \DateTimeImmutable($expires->format('Y-m-d H:i:s'), new \DateTimeZone('UTC'))
            ->setTimezone($today->getTimezone())
            ->setTime(0, 0);

        return (int) $today->diff($day)->format('%r%a');
    }
}
