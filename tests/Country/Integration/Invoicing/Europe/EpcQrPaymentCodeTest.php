<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Tests\Country\Integration\Invoicing\Europe;

use Com\Tecnick\Barcode\Barcode;
use Foresi\Country\Integration\Invoicing\CzechRepublic\CzechPaymentSymbols;
use Foresi\Country\Integration\Invoicing\Europe\EpcQrPaymentCode;
use Foresi\Invoicing\Contract\DocumentKind;
use Foresi\Invoicing\Contract\DocumentLanguage;
use Foresi\Invoicing\Contract\DocumentParty;
use Foresi\Invoicing\Contract\IssuedDocument;
use Foresi\Invoicing\Contract\Output\PaymentCode;
use Foresi\Invoicing\Contract\Output\QrErrorCorrection;
use Foresi\Invoicing\Contract\PaymentMethod;
use Foresi\Invoicing\Contract\TotalRounding;
use Foresi\Invoicing\Contract\VatRegime;
use Foresi\Party\Domain\Address;
use Foresi\Shared\Domain\Currency;
use Foresi\Shared\Domain\Money;
use PHPUnit\Framework\TestCase;

final class EpcQrPaymentCodeTest extends TestCase
{
    private const string IBAN = 'DE89370400440532013000';

    public function testTheLinesFollowVersionTwoWithoutABic(): void
    {
        $code = $this->code();

        self::assertNotNull($code);
        self::assertSame("BCD\n002\n1\nSCT\n\nExample GmbH\nDE89370400440532013000\nEUR1234.50\n\n\n20260001", $code->payload);
        self::assertSame('epc_qr', $code->format);
        self::assertSame('EPC QR', $code->caption);
        self::assertSame(QrErrorCorrection::Medium, $code->errorCorrection);
    }

    public function testAnIbanWithSpacesIsWrittenWithout(): void
    {
        self::assertStringContainsString("\nDE89370400440532013000\n", (string) $this->code(iban: 'de89 3704 0044 0532 0130 00')?->payload);
    }

    public function testAReminderOfAPartPaidInvoiceAsksForWhatIsLeft(): void
    {
        self::assertStringContainsString("\nEUR100.05\n", (string) $this->code(leftToPay: '100.05')?->payload);
    }

    public function testTheAmountBoundsOfTheStandard(): void
    {
        self::assertStringContainsString("\nEUR0.01\n", (string) $this->code(payable: '0.01')?->payload);
        self::assertStringContainsString("\nEUR999999999.99\n", (string) $this->code(payable: '999999999.99')?->payload);
        self::assertNull($this->code(payable: '1000000000.00'));
        self::assertNull($this->code(leftToPay: '0.00'));
    }

    public function testOnlyEuro(): void
    {
        self::assertNull($this->code(currency: Currency::of('CZK')));
        self::assertNull($this->code(currency: Currency::of('USD')));
    }

    public function testOnlyABankTransferToAnIban(): void
    {
        self::assertNull($this->code(method: PaymentMethod::Card));
        self::assertNull($this->code(method: PaymentMethod::Cash));
        self::assertNull($this->code(iban: null));
        self::assertNull($this->code(iban: ''));
        self::assertNull($this->code(iban: '123456789/0800'));
    }

    public function testTheNameIsCutAtSeventyCharacters(): void
    {
        $name = str_repeat('Ž', 69).'ab';

        self::assertStringContainsString("\n".str_repeat('Ž', 69)."a\n", (string) $this->code(issuer: $name)?->payload);
    }

    public function testDiacriticsStayInUtf8(): void
    {
        $payload = (string) $this->code(issuer: 'Příliš žluťoučký kůň, s.r.o.')?->payload;

        self::assertTrue(mb_check_encoding($payload, 'UTF-8'));
        self::assertStringContainsString("\nPříliš žluťoučký kůň, s.r.o.\n", $payload);
    }

    public function testALineBreakInAValueCannotStartAField(): void
    {
        self::assertStringContainsString("\nExample GmbH Berlin\n", (string) $this->code(issuer: "\tExample GmbH\r\nBerlin\n")?->payload);
    }

    public function testThePayloadNeverPassesThreeHundredThirtyOneBytes(): void
    {
        $payload = (string) $this->code(issuer: str_repeat('Ž', 70), number: str_repeat('Ř', 140))?->payload;

        self::assertLessThanOrEqual(EpcQrPaymentCode::MAX_BYTES, \strlen($payload));
        self::assertTrue(mb_check_encoding($payload, 'UTF-8'));
        self::assertStringStartsWith("BCD\n002\n1\nSCT\n\n".str_repeat('Ž', 70)."\n", $payload);
        // Version 13 at level M holds the whole payload: 69 modules a side.
        self::assertLessThanOrEqual(69, \count(new Barcode()->getBarcodeObj('QRCODE,M', $payload)->getGridArray()));
    }

    public function testTheRemittanceGivesWayToFillExactlyThreeHundredThirtyOneBytes(): void
    {
        // A two-byte name leaves 139 bytes for the remittance.
        $payload = (string) $this->code(issuer: str_repeat('Ř', 70), number: str_repeat('1', 140))?->payload;

        self::assertSame(EpcQrPaymentCode::MAX_BYTES, \strlen($payload));
        self::assertStringEndsWith("\n".str_repeat('1', 139), $payload);
    }

    public function testANameThatFillsTheCodeLeavesNoRemittanceAndNoTrailingSeparator(): void
    {
        $name = str_repeat("\u{1F600}", 70);

        self::assertSame("BCD\n002\n1\nSCT\n\n".$name."\nDE89370400440532013000\nEUR1234.50", $this->code(issuer: $name)?->payload);
    }

    public function testATenDigitVariableSymbolIsTheLongest(): void
    {
        $symbols = new CzechPaymentSymbols();

        self::assertStringEndsWith("\n20260001 /VS/1234567890", (string) $this->code(issuerCountry: 'CZ', vs: '1234567890', additions: [$symbols])?->payload);
        self::assertStringEndsWith("\n20260001", (string) $this->code(issuerCountry: 'CZ', vs: '12345678901', additions: [$symbols])?->payload);
    }

    public function testACzechIssuerAddsItsSymbolsForItsBank(): void
    {
        $payload = (string) $this->code(issuerCountry: 'CZ', vs: '20260001', constant: '0308', additions: [new CzechPaymentSymbols()])?->payload;

        self::assertStringEndsWith("\n20260001 /VS/20260001/KS/0308", $payload);
    }

    public function testAnotherIssuerAddsNoCzechSymbols(): void
    {
        $payload = (string) $this->code(issuerCountry: 'DE', vs: '20260001', additions: [new CzechPaymentSymbols()])?->payload;

        self::assertStringEndsWith("\n20260001", $payload);
    }

    public function testASymbolThatIsNoNumberIsLeftOut(): void
    {
        $payload = (string) $this->code(issuerCountry: 'CZ', vs: 'FA-1', constant: '12345', additions: [new CzechPaymentSymbols()])?->payload;

        self::assertStringEndsWith("\n20260001", $payload);
    }

    /**
     * @param list<CzechPaymentSymbols> $additions
     */
    private function code(
        ?string $iban = self::IBAN,
        string $payable = '1234.50',
        ?string $leftToPay = null,
        ?Currency $currency = null,
        PaymentMethod $method = PaymentMethod::BankTransfer,
        string $issuer = 'Example GmbH',
        string $issuerCountry = 'DE',
        string $number = '20260001',
        string $vs = '',
        string $constant = '',
        array $additions = [],
    ): ?PaymentCode {
        $currency ??= Currency::of('EUR');
        $money = static fn (string $amount): Money => Money::of($amount, $currency);

        return new EpcQrPaymentCode($additions)->for(new IssuedDocument(
            '019a0000-0000-7000-8000-000000000001',
            DocumentKind::Invoice,
            $number,
            VatRegime::Payer,
            TotalRounding::None,
            $currency,
            '25.000',
            $this->party('Customer', 'AT'),
            $this->party($issuer, $issuerCountry),
            new \DateTimeImmutable('2026-10-31'),
            new \DateTimeImmutable('2026-10-31'),
            new \DateTimeImmutable('2026-11-14'),
            $method,
            $iban,
            $vs,
            $constant,
            '',
            '',
            '',
            '',
            DocumentLanguage::English,
            [],
            [],
            $money($payable),
            $money('0.00'),
            $money($payable),
            $money('0.00'),
            $money($payable),
            false,
            null === $leftToPay ? null : $money($leftToPay),
        ));
    }

    private function party(string $name, string $country): DocumentParty
    {
        return new DocumentParty($name, null, null, new Address('Street 1', 'City', '10115', $country), '', null, '', '', null, null);
    }
}
