<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Tests\Moneta\Support;

use Foresi\Audit\Application\AuditActor;
use Foresi\Audit\Domain\ActorKind;
use Foresi\Identity\Application\MembershipDirectory;
use Foresi\Identity\Application\Organisation;
use Foresi\Identity\Application\OwnerCheck;
use Foresi\Identity\Domain\Role;
use Foresi\Moneta\Application\AccountSync;
use Foresi\Moneta\Application\Api\MonetaAccountInfo;
use Foresi\Moneta\Application\ConnectMoneta;
use Foresi\Moneta\Application\MonetaAccounts;
use Foresi\Moneta\Application\MonetaConnections;
use Foresi\Party\Application\FirmBankAccounts;
use Foresi\Shared\Application\Sealer;
use Foresi\Shared\Application\TransactionalWork;
use Foresi\Shared\Domain\Currency;
use Foresi\Tests\Banking\Support\BankingTestCase;
use Symfony\Component\Clock\MockClock;

/**
 * The firm with its account (BankingTestCase), a fake bank and the use cases of the module,
 * acting as an owner unless the test says otherwise.
 */
abstract class MonetaTestCase extends BankingTestCase
{
    protected const string TOKEN = 'plain-token-value-0123456789';
    protected const string OTHER_IBAN = self::COUNTER_IBAN;

    protected FakeMonetaClient $bank;
    protected ?Role $role = Role::Owner;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bank = new FakeMonetaClient();
    }

    protected function connecting(?Sealer $sealer = null): ConnectMoneta
    {
        $container = self::getContainer();

        return new ConnectMoneta(
            $this->bank,
            $container->get(MonetaConnections::class),
            $container->get(MonetaAccounts::class),
            $sealer ?? $container->get(Sealer::class),
            $this->ownerCheck(),
            $this->actor(),
            $container->get(TransactionalWork::class),
            new MockClock('2026-12-07 10:00:00'),
        );
    }

    protected function syncing(): AccountSync
    {
        $container = self::getContainer();

        return new AccountSync(
            $container->get(MonetaAccounts::class),
            $container->get(FirmBankAccounts::class),
            $this->ownerCheck(),
            $container->get(TransactionalWork::class),
            new MockClock('2026-12-07 10:00:00'),
        );
    }

    protected function info(string $id, string $iban = self::IBAN): MonetaAccountInfo
    {
        return new MonetaAccountInfo($id, $iban, Currency::of('CZK'), 'Business account', 'Example Firm s.r.o.');
    }

    private function actor(): AuditActor
    {
        return new class implements AuditActor {
            public function userId(): string
            {
                return 'user-1';
            }

            public function kind(): ActorKind
            {
                return ActorKind::User;
            }
        };
    }

    protected function ownerCheck(): OwnerCheck
    {
        $role = $this->role;
        $memberships = new readonly class($role) implements MembershipDirectory {
            public function __construct(private ?Role $role)
            {
            }

            public function roleOf(string $userId): ?Role
            {
                return $this->role;
            }

            public function organisationOf(string $userId): ?Organisation
            {
                return null;
            }
        };

        return new OwnerCheck($memberships, $this->actor());
    }
}
