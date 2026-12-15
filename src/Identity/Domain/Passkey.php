<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Identity\Domain;

use Doctrine\ORM\Mapping as ORM;
use Foresi\Audit\Domain\Audited;
use Foresi\Audit\Domain\AuditExcluded;
use Foresi\Shared\Contract\Privacy\NotPersonalData;
use Foresi\Shared\Contract\Privacy\PersonalData;
use Foresi\Shared\Domain\Id;

/**
 * A passkey of a person (ADR 0059): a WebAuthn credential bound to the
 * instance's host that signs them in on its own, as the device verifies the
 * person. Only the public key is kept. The person names it, so they can tell
 * their phone from their laptop. The audit records its creation, renaming and
 * removal, not each use.
 */
#[ORM\Entity]
#[ORM\Table(name: 'passkey')]
#[ORM\Index(name: 'idx_passkey_user', columns: ['user_id'])]
#[ORM\UniqueConstraint(name: 'uniq_passkey_credential', columns: ['credential_id'])]
class Passkey implements Audited
{
    public const int NAME_MAX_LENGTH = 80;
    /** The most passkeys one person keeps: one for each device they sign in from, and a security key or two. */
    public const int MAX_PER_PERSON = 10;
    /** The longest credential id WebAuthn allows is 1023 bytes, 1364 characters in base64url. */
    public const int CREDENTIAL_ID_MAX_LENGTH = 1364;

    #[ORM\Id]
    #[ORM\Column(type: 'guid')]
    private string $id;

    /** A name the person gives it, which may name them ("Jane's laptop"). */
    #[PersonalData]
    #[ORM\Column(type: 'string', length: self::NAME_MAX_LENGTH)]
    private string $name;

    /** The signature counter the authenticator reported last; 0 for one that keeps none, as synced passkeys do. */
    #[AuditExcluded]
    #[ORM\Column(name: 'sign_count', type: 'bigint', options: ['default' => 0])]
    private int|string $signCount;

    #[AuditExcluded]
    #[ORM\Column(name: 'last_used_at', type: 'datetime_immutable', nullable: true)]
    private ?\DateTimeImmutable $lastUsedAt = null;

    /** When the counter last failed to grow: a sign the key may have been copied, shown on the passkey. */
    #[ORM\Column(name: 'sign_count_regressed_at', type: 'datetime_immutable', nullable: true)]
    private ?\DateTimeImmutable $signCountRegressedAt = null;

    /**
     * @param string       $credentialId   the credential's id, base64url without padding, as the browser names it
     * @param string       $publicKey      the COSE public key, base64url without padding
     * @param list<string> $transports     how the browser can reach the authenticator (internal, hybrid, usb, nfc, ble)
     * @param string       $aaguid         the model of the authenticator, all zeros when it does not say
     * @param bool         $backupEligible whether the provider may sync it (WebAuthn's backup eligibility); it never changes
     */
    public function __construct(
        #[ORM\Column(name: 'user_id', type: 'guid')]
        private string $userId,
        string $name,
        #[NotPersonalData]
        #[ORM\Column(name: 'credential_id', type: 'string', length: self::CREDENTIAL_ID_MAX_LENGTH)]
        private string $credentialId,
        #[AuditExcluded]
        #[NotPersonalData]
        #[ORM\Column(name: 'public_key', type: 'text')]
        private string $publicKey,
        int $signCount,
        #[NotPersonalData]
        #[ORM\Column(type: 'json')]
        private array $transports,
        #[NotPersonalData]
        #[ORM\Column(type: 'string', length: 36)]
        private string $aaguid,
        #[ORM\Column(name: 'backup_eligible', type: 'boolean')]
        private bool $backupEligible,
        /** Whether the provider holds a copy elsewhere now (WebAuthn's backup state): a synced passkey. */
        #[AuditExcluded]
        #[ORM\Column(name: 'backup_state', type: 'boolean')]
        private bool $backupState,
        #[ORM\Column(name: 'created_at', type: 'datetime_immutable')]
        private \DateTimeImmutable $createdAt,
    ) {
        if ('' === $credentialId || '' === $publicKey) {
            throw new \InvalidArgumentException('A passkey needs its credential id and public key.');
        }
        if (\strlen($credentialId) > self::CREDENTIAL_ID_MAX_LENGTH) {
            throw new \InvalidArgumentException('A credential id has at most 1023 bytes.');
        }
        if ($signCount < 0) {
            throw new \InvalidArgumentException('A signature counter is never negative.');
        }
        $this->id = Id::generate();
        $this->name = self::usableName($name);
        $this->signCount = $signCount;
    }

    /**
     * @throws \InvalidArgumentException when it is blank or longer than NAME_MAX_LENGTH
     */
    public function rename(string $name): void
    {
        $this->name = self::usableName($name);
    }

    /**
     * The passkey signed the person in. A counter that did not grow, where the
     * authenticator keeps one, is recorded, not refused (OWASP Passkey Security
     * Cheat Sheet: a risk signal). Zero on both sides is an authenticator without one.
     */
    public function used(int $signCount, bool $backupState, \DateTimeImmutable $at): void
    {
        if ($signCount < 0) {
            throw new \InvalidArgumentException('A signature counter is never negative.');
        }
        $stored = $this->signCount();
        if (($signCount > 0 || $stored > 0) && $signCount <= $stored) {
            $this->signCountRegressedAt = $at;
        }
        $this->signCount = max($signCount, $stored);
        $this->backupState = $backupState;
        $this->lastUsedAt = $at;
    }

    /**
     * @throws \InvalidArgumentException when it is blank or longer than NAME_MAX_LENGTH
     */
    public static function usableName(string $name): string
    {
        $name = trim($name);
        if ('' === $name) {
            throw new \InvalidArgumentException('A passkey needs a name.');
        }
        if (mb_strlen($name) > self::NAME_MAX_LENGTH) {
            throw new \InvalidArgumentException(\sprintf('A passkey name has at most %d characters.', self::NAME_MAX_LENGTH));
        }

        return $name;
    }

    public function id(): string
    {
        return $this->id;
    }

    public function userId(): string
    {
        return $this->userId;
    }

    public function name(): string
    {
        return $this->name;
    }

    public function credentialId(): string
    {
        return $this->credentialId;
    }

    public function publicKey(): string
    {
        return $this->publicKey;
    }

    public function signCount(): int
    {
        // A bigint column comes back from the database as a string.
        return (int) $this->signCount;
    }

    /**
     * @return list<string>
     */
    public function transports(): array
    {
        return $this->transports;
    }

    public function aaguid(): string
    {
        return $this->aaguid;
    }

    public function backupEligible(): bool
    {
        return $this->backupEligible;
    }

    /** A synced passkey: the provider keeps a copy, so it works on the person's other devices too. */
    public function isSynced(): bool
    {
        return $this->backupState;
    }

    public function createdAt(): \DateTimeImmutable
    {
        return $this->createdAt;
    }

    public function lastUsedAt(): ?\DateTimeImmutable
    {
        return $this->lastUsedAt;
    }

    public function signCountRegressedAt(): ?\DateTimeImmutable
    {
        return $this->signCountRegressedAt;
    }
}
