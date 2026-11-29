<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Tests\Country\Integration\Invoicing\Europe;

use Foresi\Invoicing\Application\DocumentOutputs;
use Foresi\Invoicing\Contract\DocumentKind;
use Foresi\Invoicing\Contract\DocumentLanguage;
use Foresi\Invoicing\Contract\DocumentParty;
use Foresi\Invoicing\Contract\IssuedDocument;
use Foresi\Invoicing\Contract\Output\PaymentCode;
use Foresi\Invoicing\Contract\PaymentMethod;
use Foresi\Invoicing\Contract\Percent;
use Foresi\Invoicing\Contract\RateSummary;
use Foresi\Invoicing\Contract\TaxTreatment;
use Foresi\Invoicing\Contract\TotalRounding;
use Foresi\Invoicing\Contract\VatRegime;
use Foresi\Party\Domain\Address;
use Foresi\Shared\Domain\Currency;
use Foresi\Shared\Domain\Money;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * Which payment codes a Czech firm's invoice gets from every registered format:
 * the currency decides between the Czech and the European one.
 */
final class EuroPaymentCodesTest extends KernelTestCase
{
    public function testACrownInvoiceGetsOnlyTheCzechCode(): void
    {
        self::assertSame(['spayd'], $this->formats('CZK'));
    }

    public function testAEuroInvoiceGetsOnlyTheEpcCode(): void
    {
        self::assertSame(['epc_qr'], $this->formats('EUR'));
    }

    public function testAnotherCurrencyGetsNoCode(): void
    {
        self::assertSame([], $this->formats('USD'));
    }

    public function testACardPaymentGetsNoCode(): void
    {
        self::assertSame([], $this->formats('EUR', PaymentMethod::Card));
    }

    public function testAnInvoiceWithoutAnIbanGetsNoCode(): void
    {
        self::assertSame([], $this->formats('EUR', iban: null));
    }

    public function testTheEpcCodeOfACzechIssuerCarriesItsVariableSymbol(): void
    {
        $codes = $this->codes('EUR');

        self::assertStringEndsWith("\n20260001 /VS/20260001", $codes[0]->payload);
    }

    /**
     * @return list<string>
     */
    private function formats(string $currency, PaymentMethod $method = PaymentMethod::BankTransfer, ?string $iban = 'CZ6508000000192000145399'): array
    {
        return array_map(static fn (PaymentCode $code): string => $code->format, $this->codes($currency, $method, $iban));
    }

    /**
     * @return list<PaymentCode>
     */
    private function codes(string $currency, PaymentMethod $method = PaymentMethod::BankTransfer, ?string $iban = 'CZ6508000000192000145399'): array
    {
        $in = Currency::of($currency);
        $money = static fn (string $amount): Money => Money::of($amount, $in);
        $party = static fn (string $name, string $id): DocumentParty => new DocumentParty($name, substr($id, 2), $id, new Address('Street 1', 'City', '100 00', 'CZ'), '', null, '', '', null, null);

        return self::getContainer()->get(DocumentOutputs::class)->paymentCodes(new IssuedDocument(
            '019a0000-0000-7000-8000-000000000001',
            DocumentKind::Invoice,
            '20260001',
            VatRegime::Payer,
            TotalRounding::None,
            $in,
            'CZK' === $currency ? '1' : '25.000',
            $party('Customer', 'CZ87654321'),
            $party('Issuer', 'CZ12345679'),
            new \DateTimeImmutable('2026-10-31'),
            new \DateTimeImmutable('2026-10-31'),
            new \DateTimeImmutable('2026-11-14'),
            $method,
            $iban,
            '20260001',
            '',
            '',
            '',
            '',
            '',
            DocumentLanguage::Czech,
            [],
            [new RateSummary(TaxTreatment::Standard, Percent::fromString('21.00'), $money('100.00'), $money('21.00'), $money('121.00'))],
            $money('100.00'),
            $money('21.00'),
            $money('121.00'),
            $money('0.00'),
            $money('121.00'),
        ));
    }
}
