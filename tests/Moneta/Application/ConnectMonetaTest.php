<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Tests\Moneta\Application;

use Foresi\Identity\Domain\Role;
use Foresi\Moneta\Application\MonetaFailure;
use Foresi\Moneta\Application\MonetaRefused;
use Foresi\Moneta\Domain\ConnectionState;
use Foresi\Shared\Application\Sealer;
use Foresi\Shared\Infrastructure\Crypto\SodiumSealer;
use Foresi\Tests\Moneta\Support\MonetaTestCase;
use Foresi\Tests\Support\Scalars;

final class ConnectMonetaTest extends MonetaTestCase
{
    public function testConnectingStoresTheSealedTokenTheExpiryAndTheAccounts(): void
    {
        $this->bank->expiry = new \DateTimeImmutable('2027-03-01 10:00:00');
        $this->bank->accounts = [$this->info('A1'), $this->info('A2', self::OTHER_IBAN)];

        $connection = $this->connecting()->connect('Main', self::TOKEN);
        $this->em->clear();

        $row = $this->em->getConnection()->fetchAssociative('SELECT * FROM moneta_connection');
        self::assertIsArray($row);
        self::assertSame($connection->id(), $row['id']);
        self::assertSame('Main', $row['label']);
        self::assertSame('user-1', $row['connected_by']);
        self::assertNotSame(self::TOKEN, $row['token_sealed']);
        self::assertSame(self::TOKEN, self::getContainer()->get(Sealer::class)->open(Scalars::text($row['token_sealed'])));
        self::assertStringStartsWith('2027-03-01', Scalars::text($row['expires_at']));
        self::assertSame(ConnectionState::Active->value, $row['state']);
        $accounts = $this->em->getConnection()->fetchAllAssociative('SELECT moneta_account_id, sync_enabled, unseen FROM moneta_account ORDER BY moneta_account_id');
        self::assertCount(2, $accounts);
        self::assertSame('A1', $accounts[0]['moneta_account_id']);
        self::assertFalse((bool) $accounts[0]['sync_enabled']);
        self::assertFalse((bool) $accounts[0]['unseen']);
    }

    public function testARejectedTokenSavesNothing(): void
    {
        $this->bank->failure = MonetaFailure::rejected();

        try {
            $this->connecting()->connect('Main', self::TOKEN);
            self::fail('A rejected token was connected.');
        } catch (MonetaRefused $refused) {
            self::assertSame('token_rejected', $refused->reason());
            self::assertSame('MONETA refused the access token.', $refused->getMessage());
        }
        $this->assertNothingSaved();
    }

    public function testABankThatCannotBeReachedSavesNothing(): void
    {
        $this->bank->failure = MonetaFailure::unavailable();

        try {
            $this->connecting()->connect('Main', self::TOKEN);
            self::fail('A token was connected while the bank was down.');
        } catch (MonetaRefused $refused) {
            self::assertSame('bank_unavailable', $refused->reason());
        }
        $this->assertNothingSaved();
    }

    public function testWithoutASealingKeyNothingIsSaved(): void
    {
        $this->bank->accounts = [$this->info('A1')];

        try {
            $this->connecting(new SodiumSealer(''))->connect('Main', self::TOKEN);
            self::fail('A token was stored without a key.');
        } catch (MonetaRefused $refused) {
            self::assertSame('sealing_unavailable', $refused->reason());
        }
        $this->assertNothingSaved();
    }

    public function testReplacingKeepsSeenAccountsAddsNewOnesOffAndMarksMissingOnesUnseen(): void
    {
        $this->bank->accounts = [$this->info('A1'), $this->info('A2', self::OTHER_IBAN)];
        $connection = $this->connecting()->connect('Main', self::TOKEN);
        $kept = $this->accountId('A1');
        $this->syncing()->enable($kept);
        $this->em->clear();

        $this->bank->expiry = new \DateTimeImmutable('2028-01-01');
        $this->bank->accounts = [$this->info('A1'), $this->info('A3', 'CZ8606000000000000000019')];
        $replaced = $this->connecting()->replace($connection->id(), 'second-token-value');
        $this->em->clear();

        self::assertSame($connection->id(), $replaced->id());
        $rows = $this->em->getConnection()->fetchAllAssociative('SELECT id, moneta_account_id, sync_enabled, unseen FROM moneta_account ORDER BY moneta_account_id');
        self::assertCount(3, $rows);
        self::assertSame($kept, $rows[0]['id']);
        self::assertTrue((bool) $rows[0]['sync_enabled']);
        self::assertFalse((bool) $rows[0]['unseen']);
        self::assertTrue((bool) $rows[1]['unseen']);
        self::assertFalse((bool) $rows[1]['sync_enabled']);
        self::assertSame('A3', $rows[2]['moneta_account_id']);
        self::assertFalse((bool) $rows[2]['sync_enabled']);
        self::assertFalse((bool) $rows[2]['unseen']);
        $sealed = Scalars::text($this->em->getConnection()->fetchOne('SELECT token_sealed FROM moneta_connection'));
        self::assertSame('second-token-value', self::getContainer()->get(Sealer::class)->open($sealed));
    }

    public function testAnAccountTheNewTokenSeesAgainIsNoLongerUnseen(): void
    {
        $this->bank->accounts = [$this->info('A1')];
        $connection = $this->connecting()->connect('Main', self::TOKEN);
        $this->bank->accounts = [];
        $this->connecting()->replace($connection->id(), 'second-token-value');
        $this->em->clear();
        self::assertTrue((bool) $this->em->getConnection()->fetchOne('SELECT unseen FROM moneta_account'));

        $this->bank->accounts = [$this->info('A1')];
        $this->connecting()->replace($connection->id(), 'third-token-value');
        $this->em->clear();

        $rows = $this->em->getConnection()->fetchAllAssociative('SELECT unseen, sync_enabled FROM moneta_account');
        self::assertCount(1, $rows);
        self::assertFalse((bool) $rows[0]['unseen']);
        self::assertFalse((bool) $rows[0]['sync_enabled'], 'the sync stays off until someone switches it on');
    }

    public function testReplacingReactivatesARejectedConnection(): void
    {
        $connection = $this->connecting()->connect('Main', self::TOKEN);
        $connection->reject('rejected', 'no', new \DateTimeImmutable('2026-12-07'));
        $this->em->flush();

        $this->connecting()->replace($connection->id(), 'second-token-value');
        $this->em->clear();

        self::assertSame('active', $this->em->getConnection()->fetchOne('SELECT state FROM moneta_connection'));
    }

    public function testARejectedReplacementChangesNothing(): void
    {
        $connection = $this->connecting()->connect('Main', self::TOKEN);
        $before = $this->em->getConnection()->fetchOne('SELECT token_sealed FROM moneta_connection');
        $this->bank->failure = MonetaFailure::rejected();

        try {
            $this->connecting()->replace($connection->id(), 'bad');
            self::fail('A rejected token replaced the old one.');
        } catch (MonetaRefused $refused) {
            self::assertSame('token_rejected', $refused->reason());
        }
        self::assertSame($before, $this->em->getConnection()->fetchOne('SELECT token_sealed FROM moneta_connection'));
    }

    public function testDisconnectingKeepsRecordedMovements(): void
    {
        $this->bank->accounts = [$this->info('A1')];
        $connection = $this->connecting()->connect('Main', self::TOKEN);
        $movement = $this->recordMovement->record($this->incoming('100.00'), self::verified());
        $this->em->clear();

        $this->connecting()->disconnect($connection->id());
        $this->em->clear();

        self::assertSame(0, Scalars::int($this->em->getConnection()->fetchOne('SELECT COUNT(*) FROM moneta_connection')));
        self::assertSame(0, Scalars::int($this->em->getConnection()->fetchOne('SELECT COUNT(*) FROM moneta_account')));
        $id = $movement->id();
        self::assertSame($id, $this->movements->get($id)->id());
    }

    public function testOnlyOwnersConnect(): void
    {
        $this->role = Role::Member;
        $this->bank->accounts = [$this->info('A1')];

        foreach ([
            fn (): \Foresi\Moneta\Domain\MonetaConnection => $this->connecting()->connect('Main', self::TOKEN),
            fn (): \Foresi\Moneta\Domain\MonetaConnection => $this->connecting()->replace('any', self::TOKEN),
            fn () => $this->connecting()->disconnect('any'),
            fn () => $this->syncing()->enable('any'),
            fn () => $this->syncing()->disable('any'),
        ] as $attempt) {
            try {
                $attempt();
                self::fail('A member changed the MONETA connection.');
            } catch (MonetaRefused $refused) {
                self::assertSame('not_owner', $refused->reason());
            }
        }
        $this->assertNothingSaved();
    }

    public function testTheTokenIsNotInTheAuditLog(): void
    {
        $this->bank->accounts = [$this->info('A1')];
        $this->connecting()->connect('Main', self::TOKEN);

        $connection = $this->em->getConnection();
        $sealed = Scalars::text($connection->fetchOne('SELECT token_sealed FROM moneta_connection'));
        self::assertNotSame([], $connection->fetchAllAssociative("SELECT * FROM audit_entry WHERE entity_class LIKE '%MonetaConnection'"));
        $audit = Scalars::text(json_encode($connection->fetchAllAssociative('SELECT * FROM audit_entry')));
        self::assertStringNotContainsString(self::TOKEN, $audit);
        self::assertStringNotContainsString($sealed, $audit);
    }

    private function accountId(string $monetaId): string
    {
        return Scalars::text($this->em->getConnection()->fetchOne('SELECT id FROM moneta_account WHERE moneta_account_id = ?', [$monetaId]));
    }

    private function assertNothingSaved(): void
    {
        $db = $this->em->getConnection();
        self::assertSame(0, Scalars::int($db->fetchOne('SELECT COUNT(*) FROM moneta_connection')));
        self::assertSame(0, Scalars::int($db->fetchOne('SELECT COUNT(*) FROM moneta_account')));
    }
}
