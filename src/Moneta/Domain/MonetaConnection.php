<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Moneta\Domain;

use Doctrine\ORM\Mapping as ORM;
use Foresi\Audit\Domain\Audited;
use Foresi\Audit\Domain\AuditExcluded;
use Foresi\Shared\Domain\Id;

/**
 * A read-only token of the MONETA Money Bank API. The token is held only sealed,
 * and never written to the audit log. It expires, so the connection tracks the
 * expiry and which of the warnings before it have gone out.
 */
#[ORM\Entity]
#[ORM\Table(name: 'moneta_connection')]
class MonetaConnection implements Audited
{
    /** The days before the expiry on which a warning goes out. */
    private const array WARNING_DAYS = [14, 3];

    private const int MAX_LABEL_LENGTH = 100;

    private const int MAX_ERROR_LENGTH = 255;

    #[ORM\Id]
    #[ORM\Column(type: 'guid')]
    private string $id;

    #[ORM\Column(type: 'string', length: self::MAX_LABEL_LENGTH)]
    private string $label;

    #[AuditExcluded]
    #[ORM\Column(name: 'token_sealed', type: 'text')]
    private string $sealedToken;

    #[ORM\Column(type: 'string', length: 16, enumType: ConnectionState::class)]
    private ConnectionState $state = ConnectionState::Active;

    #[AuditExcluded]
    #[ORM\Column(name: 'last_checked_at', type: 'datetime_immutable', nullable: true)]
    private ?\DateTimeImmutable $lastCheckedAt = null;

    #[ORM\Column(name: 'last_error', type: 'string', length: self::MAX_ERROR_LENGTH, nullable: true)]
    private ?string $lastError = null;

    #[ORM\Column(name: 'warned_14', type: 'boolean', options: ['default' => false])]
    private bool $warned14 = false;

    #[ORM\Column(name: 'warned_3', type: 'boolean', options: ['default' => false])]
    private bool $warned3 = false;

    #[ORM\Column(name: 'warned_broken', type: 'boolean', options: ['default' => false])]
    private bool $warnedBroken = false;

    public function __construct(
        string $label,
        string $sealedToken,
        #[ORM\Column(name: 'expires_at', type: 'datetime_immutable', nullable: true)]
        private ?\DateTimeImmutable $expiresAt,
        #[ORM\Column(name: 'connected_by', type: 'string', length: 64)]
        private string $connectedBy,
        #[ORM\Column(name: 'connected_at', type: 'datetime_immutable')]
        private \DateTimeImmutable $connectedAt,
    ) {
        $this->id = Id::generate();
        $this->label = $this->cleanLabel($label);
        $this->sealedToken = $this->cleanToken($sealedToken);
    }

    public function id(): string
    {
        return $this->id;
    }

    public function label(): string
    {
        return $this->label;
    }

    public function sealedToken(): string
    {
        return $this->sealedToken;
    }

    public function connectedBy(): string
    {
        return $this->connectedBy;
    }

    public function connectedAt(): \DateTimeImmutable
    {
        return $this->connectedAt;
    }

    /**
     * A new token: the connection is good again, and the warnings of the old expiry are void.
     */
    public function replaceToken(string $sealed, ?\DateTimeImmutable $expiresAt, \DateTimeImmutable $now): void
    {
        $this->sealedToken = $this->cleanToken($sealed);
        $this->expiresAt = $expiresAt;
        $this->state = ConnectionState::Active;
        $this->lastError = null;
        $this->lastCheckedAt = $now;
        $this->clearWarnings();
    }

    public function state(): ConnectionState
    {
        return $this->state;
    }

    public function expiresAt(): ?\DateTimeImmutable
    {
        return $this->expiresAt;
    }

    /**
     * The bank accepted the token. A later expiry than the one known means the token was
     * renewed, so the warnings start over.
     */
    public function checked(?\DateTimeImmutable $expiresAt, \DateTimeImmutable $now): void
    {
        if ($expiresAt instanceof \DateTimeImmutable && (!$this->expiresAt instanceof \DateTimeImmutable || $expiresAt > $this->expiresAt)) {
            $this->clearWarnings();
        }
        $this->expiresAt = $expiresAt;
        $this->lastCheckedAt = $now;
    }

    public function lastCheckedAt(): ?\DateTimeImmutable
    {
        return $this->lastCheckedAt;
    }

    /**
     * The bank refused the token.
     */
    public function reject(string $code, string $message, \DateTimeImmutable $now): void
    {
        $this->state = ConnectionState::Rejected;
        $this->lastError = $this->errorText($code, $message);
        $this->lastCheckedAt = $now;
    }

    public function expire(\DateTimeImmutable $now): void
    {
        $this->state = ConnectionState::Expired;
        $this->lastError = $this->errorText('expired', 'The token has expired.');
        $this->lastCheckedAt = $now;
    }

    public function lastError(): ?string
    {
        return $this->lastError;
    }

    public function warningSent(int $daysBefore): bool
    {
        return match ($this->checkedWarningDays($daysBefore)) {
            14 => $this->warned14,
            default => $this->warned3,
        };
    }

    public function markWarningSent(int $daysBefore): void
    {
        if (14 === $this->checkedWarningDays($daysBefore)) {
            $this->warned14 = true;
        } else {
            $this->warned3 = true;
        }
    }

    /**
     * Whether the owners were told that the token stopped working.
     */
    public function brokenWarningSent(): bool
    {
        return $this->warnedBroken;
    }

    public function markBrokenWarningSent(): void
    {
        $this->warnedBroken = true;
    }

    private function clearWarnings(): void
    {
        $this->warned14 = false;
        $this->warned3 = false;
        $this->warnedBroken = false;
    }

    private function checkedWarningDays(int $daysBefore): int
    {
        if (!\in_array($daysBefore, self::WARNING_DAYS, true)) {
            throw new InvalidMonetaConnection('A warning goes out 14 or 3 days before the token expires.');
        }

        return $daysBefore;
    }

    private function cleanLabel(string $label): string
    {
        $label = trim($label);
        if ('' === $label || mb_strlen($label) > self::MAX_LABEL_LENGTH || 1 === preg_match('/[\x00-\x1F\x7F]/', $label)) {
            throw new InvalidMonetaConnection('The label of a MONETA connection is one line of up to 100 characters.');
        }

        return $label;
    }

    private function cleanToken(string $sealed): string
    {
        if ('' === $sealed) {
            throw new InvalidMonetaConnection('A MONETA connection needs a token.');
        }

        return $sealed;
    }

    private function errorText(string $code, string $message): string
    {
        return mb_substr(trim($code.': '.$message), 0, self::MAX_ERROR_LENGTH);
    }
}
