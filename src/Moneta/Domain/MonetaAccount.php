<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Moneta\Domain;

use Doctrine\ORM\Mapping as ORM;
use Foresi\Audit\Domain\Audited;
use Foresi\Audit\Domain\AuditExcluded;
use Foresi\Party\Domain\Iban;
use Foresi\Shared\Contract\Privacy\PersonalData;
use Foresi\Shared\Domain\Currency;
use Foresi\Shared\Domain\Id;

/**
 * A bank account the token of a connection sees. Only an account with sync enabled is read.
 * One IBAN syncs through one connection. The use case checks it while it holds a lock on every
 * account of that IBAN, for a clear refusal; the database holds it in syncing_iban, set only
 * while sync is on, under a plain unique index (NULLs are distinct), as Mail does (ADR 0019).
 */
#[ORM\Entity]
#[ORM\Table(name: 'moneta_account')]
#[ORM\UniqueConstraint(name: 'uniq_moneta_account_connection_account', columns: ['connection_id', 'moneta_account_id'])]
#[ORM\UniqueConstraint(name: 'uniq_moneta_account_syncing_iban', columns: ['syncing_iban'])]
class MonetaAccount implements Audited
{
    /** How far back the first read of an account goes. */
    private const int HISTORY_DAYS = 90;

    private const int MAX_ERROR_LENGTH = 255;

    #[ORM\Id]
    #[ORM\Column(type: 'guid')]
    private string $id;

    #[ORM\Column(type: 'string', length: 34)]
    #[PersonalData]
    private string $iban;

    #[ORM\Column(name: 'sync_enabled', type: 'boolean', options: ['default' => false])]
    private bool $syncEnabled = false;

    /** The IBAN while sync is on, else null: the unique index keeps one syncing account an IBAN. */
    #[AuditExcluded]
    #[ORM\Column(name: 'syncing_iban', type: 'string', length: 34, nullable: true)]
    #[PersonalData]
    private ?string $syncingIban = null;

    #[ORM\Column(name: 'first_day', type: 'date_immutable', nullable: true)]
    private ?\DateTimeImmutable $firstDay = null;

    #[AuditExcluded]
    #[ORM\Column(name: 'synced_through', type: 'date_immutable', nullable: true)]
    private ?\DateTimeImmutable $syncedThrough = null;

    #[AuditExcluded]
    #[ORM\Column(name: 'last_polled_at', type: 'datetime_immutable', nullable: true)]
    private ?\DateTimeImmutable $lastPolledAt = null;

    #[AuditExcluded]
    #[ORM\Column(name: 'last_success_at', type: 'datetime_immutable', nullable: true)]
    private ?\DateTimeImmutable $lastSuccessAt = null;

    #[ORM\Column(name: 'last_error', type: 'string', length: self::MAX_ERROR_LENGTH, nullable: true)]
    private ?string $lastError = null;

    #[ORM\Column(type: 'boolean', options: ['default' => false])]
    private bool $unseen = false;

    public function __construct(
        #[ORM\ManyToOne(targetEntity: MonetaConnection::class)]
        #[ORM\JoinColumn(name: 'connection_id', nullable: false, onDelete: 'CASCADE')]
        private MonetaConnection $connection,
        #[ORM\Column(name: 'moneta_account_id', type: 'string', length: 64)]
        private string $monetaId,
        string $iban,
        #[ORM\Column(type: 'currency', length: 3)]
        private Currency $currency,
        #[ORM\Column(type: 'string', length: 255, nullable: true)]
        private ?string $product,
        #[ORM\Column(name: 'owner_name', type: 'string', length: 255, nullable: true)]
        #[PersonalData]
        private ?string $owner,
    ) {
        if ('' === trim($monetaId)) {
            throw new InvalidMonetaConnection('A MONETA account needs the id the bank gives it.');
        }
        $this->id = Id::generate();
        $this->iban = Iban::fromString($iban)->toString();
    }

    public function id(): string
    {
        return $this->id;
    }

    public function connection(): MonetaConnection
    {
        return $this->connection;
    }

    public function monetaId(): string
    {
        return $this->monetaId;
    }

    public function iban(): string
    {
        return $this->iban;
    }

    public function currency(): Currency
    {
        return $this->currency;
    }

    public function product(): ?string
    {
        return $this->product;
    }

    public function owner(): ?string
    {
        return $this->owner;
    }

    /**
     * The holder's name as the erasure of a person leaves it (ADR 0058): the
     * bank gave it once, at connecting, and never again.
     */
    public function renameOwner(?string $owner): void
    {
        $this->owner = null === $owner ? null : mb_substr($owner, 0, 255);
    }

    public function isSyncEnabled(): bool
    {
        return $this->syncEnabled;
    }

    /**
     * Start reading the account. The first day is 90 days back, unless one was chosen before.
     */
    public function enableSync(\DateTimeImmutable $today): void
    {
        $this->syncEnabled = true;
        $this->syncingIban = $this->iban;
        $this->firstDay ??= $today->modify('-'.self::HISTORY_DAYS.' days');
    }

    public function disableSync(): void
    {
        $this->syncEnabled = false;
        $this->syncingIban = null;
    }

    public function firstDay(): ?\DateTimeImmutable
    {
        return $this->firstDay;
    }

    public function limitHistory(\DateTimeImmutable $firstDay): void
    {
        $this->firstDay = $firstDay;
    }

    public function syncedThrough(): ?\DateTimeImmutable
    {
        return $this->syncedThrough;
    }

    /**
     * A read went through to the end of the day $through; the mark only ever moves forward.
     */
    public function synced(\DateTimeImmutable $through, \DateTimeImmutable $now): void
    {
        if (!$this->syncedThrough instanceof \DateTimeImmutable || $through > $this->syncedThrough) {
            $this->syncedThrough = $through;
        }
        $this->lastPolledAt = $now;
        $this->lastSuccessAt = $now;
        $this->lastError = null;
    }

    public function failed(string $code, string $message, \DateTimeImmutable $now): void
    {
        $this->lastPolledAt = $now;
        $this->lastError = mb_substr(trim($code.': '.$message), 0, self::MAX_ERROR_LENGTH);
    }

    public function lastPolledAt(): ?\DateTimeImmutable
    {
        return $this->lastPolledAt;
    }

    public function lastSuccessAt(): ?\DateTimeImmutable
    {
        return $this->lastSuccessAt;
    }

    public function lastError(): ?string
    {
        return $this->lastError;
    }

    /**
     * The token no longer sees the account, so it is not read any more.
     */
    public function markUnseen(): void
    {
        $this->unseen = true;
        $this->syncEnabled = false;
        $this->syncingIban = null;
    }

    /**
     * The token sees the account again. Sync stays off until someone switches it on.
     */
    public function markSeen(): void
    {
        $this->unseen = false;
    }

    public function isUnseen(): bool
    {
        return $this->unseen;
    }
}
