<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Tests\Moneta\Domain;

use Foresi\Moneta\Domain\ConnectionState;
use Foresi\Moneta\Domain\InvalidMonetaConnection;
use Foresi\Moneta\Domain\MonetaAccount;
use Foresi\Moneta\Domain\MonetaConnection;
use Foresi\Shared\Domain\Currency;
use PHPUnit\Framework\TestCase;

final class MonetaEntitiesTest extends TestCase
{
    public function testEnablingSyncSetsTheFirstDayNinetyDaysBack(): void
    {
        $account = $this->account();
        self::assertFalse($account->isSyncEnabled());
        self::assertNull($account->firstDay());

        $account->enableSync(new \DateTimeImmutable('2026-12-07'));

        self::assertTrue($account->isSyncEnabled());
        self::assertSame('2026-09-08', $account->firstDay()?->format('Y-m-d'));
    }

    public function testEnablingSyncAgainKeepsAnEarlierChosenFirstDay(): void
    {
        $account = $this->account();
        $account->limitHistory(new \DateTimeImmutable('2026-01-01'));
        $account->enableSync(new \DateTimeImmutable('2026-12-07'));
        $account->disableSync();

        self::assertFalse($account->isSyncEnabled());
        self::assertSame('2026-01-01', $account->firstDay()?->format('Y-m-d'));
    }

    public function testSyncedThroughNeverMovesBack(): void
    {
        $account = $this->account();
        $now = new \DateTimeImmutable('2026-12-07 10:00');

        $account->synced(new \DateTimeImmutable('2026-12-05'), $now);
        $account->synced(new \DateTimeImmutable('2026-12-03'), $now);
        self::assertSame('2026-12-05', $account->syncedThrough()?->format('Y-m-d'));

        $account->synced(new \DateTimeImmutable('2026-12-06'), $now);
        self::assertSame('2026-12-06', $account->syncedThrough()?->format('Y-m-d'));
        self::assertEquals($now, $account->lastSuccessAt());
    }

    public function testAFailureIsRecordedAndASuccessClearsIt(): void
    {
        $account = $this->account();
        $account->failed('rate_limit', 'Too many requests.', new \DateTimeImmutable('2026-12-07 10:00'));
        self::assertSame('rate_limit: Too many requests.', $account->lastError());
        self::assertNotNull($account->lastPolledAt());
        self::assertNull($account->lastSuccessAt());

        $account->synced(new \DateTimeImmutable('2026-12-06'), new \DateTimeImmutable('2026-12-07 11:00'));
        self::assertNull($account->lastError());
    }

    public function testAnAccountTheTokenNoLongerSeesStopsSyncing(): void
    {
        $account = $this->account();
        $account->enableSync(new \DateTimeImmutable('2026-12-07'));
        $account->markUnseen();

        self::assertTrue($account->isUnseen());
        self::assertFalse($account->isSyncEnabled());
    }

    public function testTheIbanIsCompactAndUpperCase(): void
    {
        self::assertSame('CZ6508000000192000145399', $this->account()->iban());
    }

    public function testALaterExpiryClearsTheWarningsSent(): void
    {
        $now = new \DateTimeImmutable('2026-12-07 10:00');
        $connection = new MonetaConnection('Main', 'sealed', new \DateTimeImmutable('2027-01-01'), 'person-1', $now);
        $connection->markWarningSent(14);
        $connection->markWarningSent(3);
        self::assertTrue($connection->warningSent(14));
        self::assertTrue($connection->warningSent(3));

        $connection->checked(new \DateTimeImmutable('2027-01-01'), $now);
        self::assertTrue($connection->warningSent(14), 'The same expiry keeps the warnings.');

        $connection->checked(new \DateTimeImmutable('2027-03-01'), $now);
        self::assertFalse($connection->warningSent(14));
        self::assertFalse($connection->warningSent(3));
        self::assertSame('2027-03-01', $connection->expiresAt()?->format('Y-m-d'));
        self::assertEquals($now, $connection->lastCheckedAt());
    }

    public function testReplacingTheTokenMakesItActiveAgain(): void
    {
        $now = new \DateTimeImmutable('2026-12-07 10:00');
        $connection = new MonetaConnection('Main', 'sealed-1', null, 'person-1', $now);
        self::assertSame(ConnectionState::Active, $connection->state());

        $connection->reject('invalid_token', 'The token was refused.', $now);
        self::assertSame(ConnectionState::Rejected, $connection->state());
        self::assertSame('invalid_token: The token was refused.', $connection->lastError());

        $connection->markWarningSent(3);
        $connection->replaceToken('sealed-2', new \DateTimeImmutable('2027-06-01'), $now);

        self::assertSame(ConnectionState::Active, $connection->state());
        self::assertSame('sealed-2', $connection->sealedToken());
        self::assertNull($connection->lastError());
        self::assertFalse($connection->warningSent(3));
        self::assertSame('2027-06-01', $connection->expiresAt()?->format('Y-m-d'));
    }

    public function testAnExpiredTokenIsMarkedExpired(): void
    {
        $connection = new MonetaConnection('Main', 'sealed', null, 'person-1', new \DateTimeImmutable('2026-12-07'));
        $connection->expire(new \DateTimeImmutable('2026-12-08'));

        self::assertSame(ConnectionState::Expired, $connection->state());
    }

    public function testOnlyFourteenAndThreeDayWarningsExist(): void
    {
        $connection = new MonetaConnection('Main', 'sealed', null, 'person-1', new \DateTimeImmutable('2026-12-07'));

        $this->expectException(InvalidMonetaConnection::class);
        $connection->markWarningSent(7);
    }

    public function testAnEmptyLabelOrTokenIsRefused(): void
    {
        $now = new \DateTimeImmutable('2026-12-07');
        foreach ([['  ', 'sealed'], ['Main', '']] as [$label, $token]) {
            try {
                new MonetaConnection($label, $token, null, 'person-1', $now);
                self::fail('A connection needs a label and a token.');
            } catch (InvalidMonetaConnection) {
                $this->addToAssertionCount(1);
            }
        }

        $connection = new MonetaConnection('Main', 'sealed', null, 'person-1', $now);
        $this->expectException(InvalidMonetaConnection::class);
        $connection->replaceToken('', null, $now);
    }

    public function testAMarkOnTheSameDayKeepsTheStoredOne(): void
    {
        $account = $this->account();
        $first = new \DateTimeImmutable('2026-12-05');
        $account->synced($first, new \DateTimeImmutable('2026-12-06 10:00'));

        $account->synced(new \DateTimeImmutable('2026-12-05'), new \DateTimeImmutable('2026-12-06 11:00'));

        self::assertSame($first, $account->syncedThrough(), 'an equal day writes nothing');
    }

    public function testTheErrorOfAnAccountIsTrimmedAndCutToTheColumnInCharacters(): void
    {
        $account = $this->account();
        $now = new \DateTimeImmutable('2026-12-07 10:00');

        $account->failed('unavailable', "MONETA cannot be reached. \n", $now);
        self::assertSame('unavailable: MONETA cannot be reached.', $account->lastError());

        $account->failed('unexpected', str_repeat('é', 300), $now);
        self::assertSame('unexpected: '.str_repeat('é', 255 - 12), $account->lastError());
    }

    public function testTheErrorOfAConnectionIsTrimmedAndCutToTheColumnInCharacters(): void
    {
        $connection = new MonetaConnection('Main', 'sealed', null, 'person-1', new \DateTimeImmutable('2026-12-07'));
        $now = new \DateTimeImmutable('2026-12-07 10:00');

        $connection->reject('rejected', "MONETA refused the access token.\n ", $now);
        self::assertSame('rejected: MONETA refused the access token.', $connection->lastError());

        $connection->reject('unexpected', str_repeat('é', 300), $now);
        self::assertSame('unexpected: '.str_repeat('é', 255 - 12), $connection->lastError());
    }

    public function testTheNameOfTheHolderIsCutToTheColumnInCharacters(): void
    {
        $account = $this->account();

        $account->renameOwner(str_repeat('é', 300));
        self::assertSame(str_repeat('é', 255), $account->owner());

        $account->renameOwner(null);
        self::assertNull($account->owner());
    }

    public function testALabelIsOneLineOfUpToOneHundredCharacters(): void
    {
        $now = new \DateTimeImmutable('2026-12-07');
        self::assertSame(str_repeat('a', 100), new MonetaConnection(str_repeat('a', 100), 'sealed', null, 'person-1', $now)->label());
        self::assertSame(str_repeat('é', 100), new MonetaConnection(str_repeat('é', 100), 'sealed', null, 'person-1', $now)->label(), 'counted in characters, not bytes');

        foreach ([str_repeat('a', 101), "Main\naccount", "Main\taccount"] as $label) {
            try {
                new MonetaConnection($label, 'sealed', null, 'person-1', $now);
                self::fail('The label was taken: '.json_encode($label));
            } catch (InvalidMonetaConnection) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function testAnAccountNeedsTheIdTheBankGivesIt(): void
    {
        $connection = new MonetaConnection('Main', 'sealed', null, 'person-1', new \DateTimeImmutable('2026-12-07'));

        $this->expectException(InvalidMonetaConnection::class);
        new MonetaAccount($connection, '  ', 'CZ6508000000192000145399', Currency::of('CZK'), null, null);
    }

    private function account(): MonetaAccount
    {
        $connection = new MonetaConnection('Main', 'sealed', null, 'person-1', new \DateTimeImmutable('2026-12-07'));

        return new MonetaAccount($connection, '12345', 'cz65 0800 0000 1920 0014 5399', Currency::of('CZK'), 'Business account', 'Example s.r.o.');
    }
}
