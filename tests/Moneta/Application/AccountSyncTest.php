<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Tests\Moneta\Application;

use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Foresi\Moneta\Application\AccountSync;
use Foresi\Moneta\Application\MonetaAccounts;
use Foresi\Moneta\Application\MonetaRefused;
use Foresi\Moneta\Domain\MonetaAccount;
use Foresi\Party\Application\FirmBankAccounts;
use Foresi\Shared\Application\TransactionalWork;
use Foresi\Tests\Moneta\Support\MonetaTestCase;
use Foresi\Tests\Party\Support\FirmAccounts;
use Foresi\Tests\Support\Scalars;
use Symfony\Component\Clock\MockClock;

final class AccountSyncTest extends MonetaTestCase
{
    public function testEnablingAndDisablingSwitchesTheSync(): void
    {
        $this->bank->accounts = [$this->info('A1')];
        $this->connecting()->connect('Main', self::TOKEN);
        $id = $this->accountId('A1');

        $this->syncing()->enable($id);
        $row = $this->em->getConnection()->fetchAssociative('SELECT sync_enabled, first_day FROM moneta_account');
        self::assertIsArray($row);
        self::assertTrue((bool) $row['sync_enabled']);
        self::assertSame('2026-09-08', Scalars::text($row['first_day']));
        $account = self::getContainer()->get(MonetaAccounts::class)->get($id);
        self::assertSame('2026-09-08 00:00:00', $account->firstDay()?->format('Y-m-d H:i:s'), 'a whole day, as the column keeps it');

        $this->syncing()->disable($id);
        self::assertFalse((bool) $this->em->getConnection()->fetchOne('SELECT sync_enabled FROM moneta_account'));
    }

    public function testSyncIsOnlyForAMatchedFirmAccount(): void
    {
        $this->bank->accounts = [$this->info('A1', 'CZ8606000000000000000019')];
        $this->connecting()->connect('Main', self::TOKEN);

        $this->assertRefused('no_firm_account', $this->accountId('A1'));
    }

    public function testSyncCannotBeSwitchedOnForAnArchivedAccount(): void
    {
        $this->bank->accounts = [$this->info('A1')];
        $this->connecting()->connect('Main', self::TOKEN);
        FirmAccounts::archiveAll($this->em);
        $this->em->flush();

        $this->assertRefused('firm_account_archived', $this->accountId('A1'));
    }

    public function testOnlyOneConnectionSyncsAnIban(): void
    {
        $this->bank->accounts = [$this->info('A1')];
        $this->connecting()->connect('First', self::TOKEN);
        $this->connecting()->connect('Second', 'another-token-value');
        $ids = $this->em->getConnection()->fetchFirstColumn('SELECT a.id FROM moneta_account a JOIN moneta_connection c ON c.id = a.connection_id ORDER BY c.label');
        self::assertCount(2, $ids);

        $this->syncing()->enable(Scalars::text($ids[0]));
        $this->syncing()->enable(Scalars::text($ids[0]));
        $this->assertRefused('iban_synced_elsewhere', Scalars::text($ids[1]), stillSyncing: 1);
    }

    public function testAnAccountTheTokenNoLongerSeesCannotBeSwitchedOn(): void
    {
        $this->bank->accounts = [$this->info('A1')];
        $connection = $this->connecting()->connect('Main', self::TOKEN);
        $this->bank->accounts = [];
        $this->connecting()->replace($connection->id(), 'second-token-value');

        $this->assertRefused('account_not_visible', $this->accountId('A1'));
    }

    public function testAnUnknownAccountIsRefused(): void
    {
        $this->assertRefused('not_found', '00000000-0000-4000-8000-000000000000');
    }

    public function testTheDatabaseKeepsOneSyncingAccountAnIbanAndFreesItWhenSyncStops(): void
    {
        $this->bank->accounts = [$this->info('A1')];
        $this->connecting()->connect('First', self::TOKEN);
        $this->connecting()->connect('Second', 'another-token-value');
        $ids = $this->em->getConnection()->fetchFirstColumn('SELECT a.id FROM moneta_account a JOIN moneta_connection c ON c.id = a.connection_id ORDER BY c.label');
        $syncing = 'SELECT id FROM moneta_account WHERE syncing_iban IS NOT NULL';

        $this->syncing()->enable(Scalars::text($ids[0]));
        self::assertSame([$ids[0]], $this->em->getConnection()->fetchFirstColumn($syncing));
        $this->syncing()->disable(Scalars::text($ids[0]));
        self::assertSame([], $this->em->getConnection()->fetchFirstColumn($syncing));
        $this->syncing()->enable(Scalars::text($ids[1]));
        self::assertSame([$ids[1]], $this->em->getConnection()->fetchFirstColumn($syncing));

        // Code that skipped the use case still cannot make a second syncing account of the IBAN.
        $this->expectException(UniqueConstraintViolationException::class);
        $this->em->getConnection()->executeStatement('UPDATE moneta_account SET sync_enabled = true, syncing_iban = iban WHERE id = ?', [$ids[0]]);
    }

    public function testSwitchingOnLocksTheAccountsOfTheIbanBeforeItLooksForAnotherOne(): void
    {
        $this->bank->accounts = [$this->info('A1')];
        $this->connecting()->connect('Main', self::TOKEN);
        $container = self::getContainer();
        $accounts = new class($container->get(MonetaAccounts::class)) implements MonetaAccounts {
            /** @var list<string> */
            public array $calls = [];

            public function __construct(private readonly MonetaAccounts $inner)
            {
            }

            public function get(string $id): MonetaAccount
            {
                return $this->inner->get($id);
            }

            public function current(string $id): ?MonetaAccount
            {
                return $this->inner->current($id);
            }

            public function ofConnection(string $connectionId): array
            {
                return $this->inner->ofConnection($connectionId);
            }

            public function syncing(): array
            {
                return $this->inner->syncing();
            }

            public function syncingIban(string $iban): ?MonetaAccount
            {
                $this->calls[] = 'syncingIban '.$iban;

                return $this->inner->syncingIban($iban);
            }

            public function lockIban(string $iban): void
            {
                $this->calls[] = 'lockIban '.$iban;
                $this->inner->lockIban($iban);
            }

            public function add(MonetaAccount $account): void
            {
                $this->inner->add($account);
            }

            public function remove(MonetaAccount $account): void
            {
                $this->inner->remove($account);
            }
        };
        $sync = new AccountSync($accounts, $container->get(FirmBankAccounts::class), $this->ownerCheck(), $container->get(TransactionalWork::class), new MockClock('2026-12-07 10:00:00'));

        $sync->enable($this->accountId('A1'));

        self::assertSame(['lockIban '.self::IBAN, 'syncingIban '.self::IBAN], $accounts->calls);
    }

    private function assertRefused(string $reason, string $accountId, int $stillSyncing = 0): void
    {
        try {
            $this->syncing()->enable($accountId);
            self::fail('The sync was switched on.');
        } catch (MonetaRefused $refused) {
            self::assertSame($reason, $refused->reason());
        }
        self::assertSame($stillSyncing, Scalars::int($this->em->getConnection()->fetchOne('SELECT COUNT(*) FROM moneta_account WHERE sync_enabled = true')));
    }

    private function accountId(string $monetaId): string
    {
        return Scalars::text($this->em->getConnection()->fetchOne('SELECT id FROM moneta_account WHERE moneta_account_id = ?', [$monetaId]));
    }
}
