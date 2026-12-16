<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Tests\Banking\Support;

use Foresi\Banking\Application\PairingRefused;
use Foresi\Banking\Application\PaymentPairing;
use Foresi\Banking\Domain\BankMovement;
use Foresi\Shared\Domain\Currency;

/**
 * The pairing of the container, whose invoices refuse every payment, as one that is
 * not payable refuses it under its lock.
 */
final readonly class RefusingPaymentPairing implements PaymentPairing
{
    public function __construct(private PaymentPairing $pairing)
    {
    }

    public function isAvailable(): bool
    {
        return $this->pairing->isAvailable();
    }

    public function lock(array $documentIds): void
    {
        $this->pairing->lock($documentIds);
    }

    public function isSettled(string $documentId, bool $incoming): bool
    {
        return $this->pairing->isSettled($documentId, $incoming);
    }

    public function pay(BankMovement $movement, array $allocations): string
    {
        throw new PairingRefused(PairingRefused::PAYMENT_REFUSED, 'invoice.payment.refused.not_payable');
    }

    public function cancel(string $paymentId): void
    {
        $this->pairing->cancel($paymentId);
    }

    public function settlementLimit(Currency $currency): ?int
    {
        return $this->pairing->settlementLimit($currency);
    }

    public function isLive(string $movementId): bool
    {
        return $this->pairing->isLive($movementId);
    }

    public function documentsOf(array $paymentIds): array
    {
        return $this->pairing->documentsOf($paymentIds);
    }

    public function documentUrl(string $documentId): ?string
    {
        return $this->pairing->documentUrl($documentId);
    }
}
