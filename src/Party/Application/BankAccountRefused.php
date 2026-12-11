<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Party\Application;

use Foresi\Shared\Contract\RefusalKind;
use Foresi\Shared\Contract\Refused;

/**
 * A change to a firm's bank account that the rules do not allow, alike on the
 * screen and over the API (ADR 0032). Nothing was written. The screen shows
 * key(), a translation key under "bank.account.refused"; the API answers the
 * reason with the message.
 */
final class BankAccountRefused extends \DomainException implements Refused
{
    private const array MESSAGES = [
        'invalid_iban' => 'The account is neither an IBAN nor a domestic account number of the firm\'s country.',
        'duplicate' => 'The firm has this account already, maybe archived: existing_id names it.',
        'currency_locked' => 'The account has bank movements, which are in its currency, so the currency stays.',
        'archived_primary' => 'An archived account cannot be the primary one.',
        'unknown_currency' => 'The currency is not an ISO 4217 code Foresi knows.',
        'owner_only' => 'Only the owner of the organisation manages the firm\'s bank accounts.',
    ];

    /**
     * @param string|null $existingId the account the firm has already, for a duplicate
     */
    public function __construct(public readonly BankAccountRefusal $reason, private readonly ?string $existingId = null)
    {
        parent::__construct(self::MESSAGES[$reason->value]);
    }

    /**
     * The translation key the screen shows.
     */
    public function key(): string
    {
        return 'bank.account.refused.'.$this->reason->value;
    }

    public function reason(): string
    {
        return $this->reason->value;
    }

    public function kind(): RefusalKind
    {
        return match ($this->reason) {
            BankAccountRefusal::InvalidIban, BankAccountRefusal::UnknownCurrency => RefusalKind::Invalid,
            BankAccountRefusal::OwnerOnly => RefusalKind::Forbidden,
            BankAccountRefusal::Duplicate, BankAccountRefusal::CurrencyLocked, BankAccountRefusal::ArchivedPrimary => RefusalKind::Conflict,
        };
    }

    public function field(): ?string
    {
        return match ($this->reason) {
            BankAccountRefusal::InvalidIban => 'account',
            BankAccountRefusal::UnknownCurrency => 'currency',
            default => null,
        };
    }

    public function details(): array
    {
        return null === $this->existingId ? [] : ['existing_id' => $this->existingId];
    }
}
