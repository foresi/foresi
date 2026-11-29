<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Acme\Fleet\Tests;

use Acme\Fleet\Infrastructure\Invoicing\FleetCardPaymentCode;
use Foresi\Invoicing\Application\DocumentOutputs;
use Foresi\Invoicing\Contract\DocumentKind;
use Foresi\Invoicing\Contract\DocumentLanguage;
use Foresi\Invoicing\Contract\DocumentParty;
use Foresi\Invoicing\Contract\IssuedDocument;
use Foresi\Invoicing\Contract\Output\PaymentCode;
use Foresi\Invoicing\Contract\PaymentMethod;
use Foresi\Invoicing\Contract\TotalRounding;
use Foresi\Invoicing\Contract\VatRegime;
use Foresi\Party\Domain\Address;
use Foresi\Shared\Domain\Currency;
use Foresi\Shared\Domain\Money;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * A payment code format of another vendor plugs into Invoicing by its tag alone.
 */
final class FleetCardPaymentCodeTest extends KernelTestCase
{
    public function testADocumentPaidByCardGetsTheFleetCode(): void
    {
        $code = new FleetCardPaymentCode()->for($this->document(PaymentMethod::Card));

        self::assertEquals(new PaymentCode('acme_fleet_card', 'ACMEFLEET:20260001:121000:CZK', 'Fleet card'), $code);
        self::assertNull(new FleetCardPaymentCode()->for($this->document(PaymentMethod::BankTransfer)));
    }

    public function testInvoicingAsksTheFormatWithoutAnyChangeToIt(): void
    {
        $codes = self::getContainer()->get(DocumentOutputs::class)->paymentCodes($this->document(PaymentMethod::Card));

        self::assertContains('acme_fleet_card', array_map(static fn (PaymentCode $code): string => $code->format, $codes));
    }

    private function document(PaymentMethod $method): IssuedDocument
    {
        $money = static fn (string $amount): Money => Money::of($amount, Currency::of('CZK'));
        $party = static fn (string $name): DocumentParty => new DocumentParty($name, '12345679', '', new Address('Street 1', 'City', '100 00', 'CZ'), '', null, '', '', null, null);

        return new IssuedDocument('019a0000-0000-7000-8000-000000000001', DocumentKind::Invoice, '20260001', VatRegime::Payer, TotalRounding::WholeUnit, Currency::of('CZK'), '1', $party('Example Customer'), $party('Example Firm'), new \DateTimeImmutable('2026-10-31'), new \DateTimeImmutable('2026-10-31'), new \DateTimeImmutable('2026-11-14'), $method, null, '20260001', '', '', '', '', '', DocumentLanguage::English, [], [], $money('1000.00'), $money('210.00'), $money('1210.00'), $money('0.00'), $money('1210.00'));
    }
}
