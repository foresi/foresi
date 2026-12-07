<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Moneta\Application;

use Foresi\Shared\Contract\RefusalKind;
use Foresi\Shared\Contract\Refused;

/**
 * Why a MONETA token cannot be connected, replaced or disconnected, or an
 * account's sync switched; the reason is stable over every surface (ADR 0032).
 */
final class MonetaRefused extends \DomainException implements Refused
{
    public const array REASONS = [
        'token_rejected', 'bank_unavailable', 'sealing_unavailable', 'no_firm_account', 'firm_account_archived',
        'iban_synced_elsewhere', 'account_not_visible', 'not_owner', 'unknown',
    ];

    /** What each reason tells an agent, in English. */
    private const array MESSAGES = [
        'token_rejected' => 'MONETA refused the access token.',
        'bank_unavailable' => 'MONETA could not be asked just now; try again later.',
        'sealing_unavailable' => 'No key is configured to keep the token safe, so it is not stored.',
        'no_firm_account' => 'The IBAN of this account is not a bank account of the firm; add it to the firm first.',
        'firm_account_archived' => 'The firm account of this IBAN is archived; restore it first.',
        'iban_synced_elsewhere' => 'Another connection already syncs this IBAN.',
        'account_not_visible' => 'The token of the connection no longer sees this account.',
        'not_owner' => 'Only the owner of the organisation connects MONETA and switches the sync.',
        'unknown' => 'There is no such MONETA connection or account.',
    ];

    public function __construct(public readonly string $reason)
    {
        if (!\in_array($reason, self::REASONS, true)) {
            throw new \InvalidArgumentException(sprintf('Unknown reason "%s".', $reason));
        }
        parent::__construct(self::MESSAGES[$reason]);
    }

    public function reason(): string
    {
        return 'unknown' === $this->reason ? 'not_found' : $this->reason;
    }

    public function kind(): RefusalKind
    {
        return match ($this->reason) {
            'unknown' => RefusalKind::NotFound,
            'not_owner' => RefusalKind::Forbidden,
            'iban_synced_elsewhere' => RefusalKind::Conflict,
            'bank_unavailable', 'sealing_unavailable' => RefusalKind::Unavailable,
            default => RefusalKind::Invalid,
        };
    }

    public function field(): ?string
    {
        return 'token_rejected' === $this->reason ? 'token' : null;
    }

    public function details(): array
    {
        return [];
    }
}
