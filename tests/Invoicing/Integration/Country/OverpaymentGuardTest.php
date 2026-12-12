<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Tests\Invoicing\Integration\Country;

use Foresi\Invoicing\Application\AllocationRequest;
use Foresi\Invoicing\Application\InvoicePayments;
use Foresi\Invoicing\Application\PaymentRefused;
use Foresi\Invoicing\Application\PaymentRequest;
use Foresi\Invoicing\Application\RecordPayment;
use Foresi\Invoicing\Contract\PaymentMethod;
use Foresi\Invoicing\Domain\Invoice;
use Foresi\Invoicing\Domain\Payment;
use Foresi\Invoicing\Domain\PaymentDirection;
use Foresi\Invoicing\Domain\PaymentSource;
use Foresi\Shared\Domain\Currency;
use Foresi\Shared\Domain\Money;
use Foresi\Tests\Invoicing\Application\InvoiceTestCase;

/**
 * A payment whose request does not allow an overpayment pays what is still to
 * pay on an invoice of 1 210 and no more, checked under its lock: a part, then
 * the rest, then nothing. The screen and the bank still record an overpayment.
 */
final class OverpaymentGuardTest extends InvoiceTestCase
{
    public function testPartsUpToWhatIsDueAreRecordedAndNoMore(): void
    {
        $invoice = $this->issue->issue($this->input());

        $this->expectRefused(PaymentRefused::OVERPAID, fn (): Payment => $this->record($invoice, '1210.01'));
        $this->record($invoice, '600.00');
        $this->expectRefused(PaymentRefused::OVERPAID, fn (): Payment => $this->record($invoice, '610.01'));
        $this->record($invoice, '610.00');
        $this->expectRefused(PaymentRefused::ALREADY_PAID, fn (): Payment => $this->record($invoice, '0.01'));

        self::assertSame(121000, $this->payments()->paidOf($this->store->get($invoice->id()))->minor());
    }

    public function testAnOverpaymentIsRecordedWhereTheRequestAllowsIt(): void
    {
        $invoice = $this->issue->issue($this->input());

        $this->record($invoice, '1300.00', allow: true);

        self::assertSame(-9000, $this->payments()->remainingOf($this->store->get($invoice->id()))->minor());
    }

    public function testARefundIsNotTakenForAnOverpayment(): void
    {
        $invoice = $this->issue->issue($this->input());
        $this->record($invoice, '1210.00');
        $this->correctionOf($invoice, '-400.00');
        $this->em->clear();

        $this->record($this->store->get($invoice->id()), '484.00', direction: PaymentDirection::Refund);

        self::assertSame(72600, $this->payments()->paidOf($this->store->get($invoice->id()))->minor());
    }

    private function record(Invoice $invoice, string $amount, bool $allow = false, PaymentDirection $direction = PaymentDirection::Incoming): Payment
    {
        $czk = Money::of($amount, Currency::of('CZK'));
        $payment = self::getContainer()->get(RecordPayment::class)->record(new PaymentRequest(new \DateTimeImmutable('-1 day'), $czk, PaymentMethod::BankTransfer, PaymentSource::Manual, null, '', [new AllocationRequest($invoice->id(), $czk)], $direction, $allow));
        $this->em->clear();

        return $payment;
    }

    private function expectRefused(string $reason, \Closure $call): void
    {
        try {
            $call();
            self::fail('The payment was recorded.');
        } catch (PaymentRefused $refused) {
            self::assertSame($reason, $refused->reason);
        }
    }

    private function payments(): InvoicePayments
    {
        return self::getContainer()->get(InvoicePayments::class);
    }
}
