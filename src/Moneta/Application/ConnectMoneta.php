<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Moneta\Application;

use Foresi\Audit\Application\AuditActor;
use Foresi\Identity\Application\OwnerCheck;
use Foresi\Moneta\Application\Api\MonetaAccountInfo;
use Foresi\Moneta\Domain\InvalidMonetaConnection;
use Foresi\Moneta\Domain\MonetaAccount;
use Foresi\Moneta\Domain\MonetaConnection;
use Foresi\Shared\Application\Sealer;
use Foresi\Shared\Application\SealerUnavailable;
use Foresi\Shared\Application\TransactionalWork;
use Psr\Clock\ClockInterface;

/**
 * Connects a MONETA token, replaces it and disconnects it. The bank is asked
 * first, so a token it refuses is never stored; the token is kept sealed only.
 * Never log the token.
 */
final readonly class ConnectMoneta
{
    public function __construct(
        private MonetaClient $client,
        private MonetaConnections $connections,
        private MonetaAccounts $accounts,
        private Sealer $sealer,
        private OwnerCheck $owner,
        private AuditActor $actor,
        private TransactionalWork $transaction,
        private ClockInterface $clock,
    ) {
    }

    /**
     * @throws MonetaRefused
     */
    public function connect(string $label, #[\SensitiveParameter] string $token): MonetaConnection
    {
        $this->denyUnlessOwner();
        $sealed = $this->seal($token);
        [$expiry, $seen] = $this->askTheBank($token);
        $now = \DateTimeImmutable::createFromInterface($this->clock->now());

        try {
            $connection = new MonetaConnection($label, $sealed, $expiry, $this->actor->userId() ?? 'system', $now);
        } catch (InvalidMonetaConnection) {
            throw new \InvalidArgumentException('The label of a MONETA connection is one line of up to 100 characters.');
        }
        $this->transaction->run(function () use ($connection, $seen): void {
            $this->connections->add($connection);
            foreach ($seen as $info) {
                $this->accounts->add($this->newAccount($connection, $info));
            }
        });

        return $connection;
    }

    /**
     * A new token for the connection: the accounts it sees are reconciled by the id the bank gives them.
     *
     * @throws MonetaRefused
     */
    public function replace(string $connectionId, #[\SensitiveParameter] string $token): MonetaConnection
    {
        $this->denyUnlessOwner();
        $sealed = $this->seal($token);
        [$expiry, $seen] = $this->askTheBank($token);
        $now = \DateTimeImmutable::createFromInterface($this->clock->now());

        return $this->transaction->run(function () use ($connectionId, $sealed, $expiry, $seen, $now): MonetaConnection {
            $connection = $this->connection($connectionId);
            $connection->replaceToken($sealed, $expiry, $now);

            $known = [];
            foreach ($this->accounts->ofConnection($connection->id()) as $account) {
                $known[$account->monetaId()] = $account;
            }
            $seenIds = [];
            foreach ($seen as $info) {
                $seenIds[$info->id] = true;
                if (isset($known[$info->id])) {
                    $known[$info->id]->markSeen();
                } else {
                    $this->accounts->add($this->newAccount($connection, $info));
                }
            }
            foreach ($known as $monetaId => $account) {
                if (!isset($seenIds[$monetaId])) {
                    $account->markUnseen();
                }
            }

            return $connection;
        });
    }

    /**
     * Forgets the token and the accounts; the movements already recorded stay where they are.
     *
     * @throws MonetaRefused
     */
    public function disconnect(string $connectionId): void
    {
        $this->denyUnlessOwner();
        $this->transaction->run(function () use ($connectionId): void {
            $connection = $this->connection($connectionId);
            foreach ($this->accounts->ofConnection($connection->id()) as $account) {
                $this->accounts->remove($account);
            }
            $this->connections->remove($connection);
        });
    }

    private function denyUnlessOwner(): void
    {
        if (!$this->owner->isOwner()) {
            throw new MonetaRefused('not_owner');
        }
    }

    private function seal(#[\SensitiveParameter] string $token): string
    {
        if (!$this->sealer->isConfigured()) {
            throw new MonetaRefused('sealing_unavailable');
        }
        try {
            return $this->sealer->seal($token);
        } catch (SealerUnavailable) {
            throw new MonetaRefused('sealing_unavailable');
        }
    }

    /**
     * @return array{0: ?\DateTimeImmutable, 1: list<MonetaAccountInfo>}
     */
    private function askTheBank(#[\SensitiveParameter] string $token): array
    {
        try {
            return [$this->client->expiry($token), $this->client->accounts($token)];
        } catch (MonetaFailure $failure) {
            throw new MonetaRefused(MonetaFailure::REJECTED === $failure->code() ? 'token_rejected' : 'bank_unavailable');
        }
    }

    private function connection(string $id): MonetaConnection
    {
        try {
            return $this->connections->get($id);
        } catch (InvalidMonetaConnection) {
            throw new MonetaRefused('unknown');
        }
    }

    private function newAccount(MonetaConnection $connection, MonetaAccountInfo $info): MonetaAccount
    {
        return new MonetaAccount($connection, $info->id, $info->iban, $info->currency, $info->product, $info->owner);
    }
}
