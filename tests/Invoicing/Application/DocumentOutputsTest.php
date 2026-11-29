<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Tests\Invoicing\Application;

use Foresi\Invoicing\Application\DocumentOutputs;
use Foresi\Invoicing\Application\InvoicingCountries;
use Foresi\Invoicing\Contract\DocumentKind;
use Foresi\Invoicing\Contract\DocumentLanguage;
use Foresi\Invoicing\Contract\DocumentParty;
use Foresi\Invoicing\Contract\ElectronicFile;
use Foresi\Invoicing\Contract\InvoicingCountry;
use Foresi\Invoicing\Contract\IssuedDocument;
use Foresi\Invoicing\Contract\Output\PaymentCode;
use Foresi\Invoicing\Contract\PaymentMethod;
use Foresi\Invoicing\Contract\TotalRounding;
use Foresi\Invoicing\Contract\VatRegime;
use Foresi\Party\Domain\Address;
use Foresi\Shared\Domain\Currency;
use Foresi\Shared\Domain\Money;
use Foresi\Tests\Invoicing\Support\FixedElectronicFile;
use Foresi\Tests\Invoicing\Support\FixedPaymentCode;
use Foresi\Tests\Invoicing\Support\LegacyOutputCountry;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\IgnoreDeprecations;
use PHPUnit\Framework\TestCase;

/**
 * Every format that applies, in the order given (the tag's priority), with the
 * rules of the kind kept in one place.
 */
final class DocumentOutputsTest extends TestCase
{
    public function testEveryCodeThatAppliesInTheOrderOfTheFormats(): void
    {
        $outputs = $this->outputs([new FixedPaymentCode('first'), new FixedPaymentCode('declines', false), new FixedPaymentCode('second')], []);

        self::assertSame(['first', 'second'], array_map(static fn (PaymentCode $code): string => $code->format, $outputs->paymentCodes($this->document())));
        self::assertSame('FIRST:20260001', $outputs->paymentCodes($this->document())[0]->payload);
    }

    public function testEveryFileThatAppliesInTheOrderOfTheFormats(): void
    {
        $outputs = $this->outputs([], [new FixedElectronicFile('isdoc', 'isdoc'), new FixedElectronicFile('declines', applies: false), new FixedElectronicFile('peppol', embed: false)]);

        self::assertSame(['isdoc', 'peppol'], array_map(static fn (ElectronicFile $file): string => $file->format, $outputs->electronicFiles($this->document())));
        self::assertSame(['isdoc'], array_map(static fn (ElectronicFile $file): string => $file->format, $outputs->embeddedFiles($this->document())), 'only the embedded ones go into the PDF');
    }

    /**
     * @return iterable<string, array{IssuedDocument}>
     */
    public static function documentsWithoutAnything(): iterable
    {
        yield 'in the trash' => [self::issued(DocumentKind::Invoice, '1210.00', trashed: true)];
        yield 'a tax document on payment' => [self::issued(DocumentKind::PaymentTaxDocument, '1210.00')];
    }

    #[DataProvider('documentsWithoutAnything')]
    public function testADocumentInTheTrashOrPaidByItsPaymentCarriesNothingAndNoFormatIsAsked(IssuedDocument $document): void
    {
        $code = new FixedPaymentCode('code');
        $file = new FixedElectronicFile('file');
        $outputs = $this->outputs([$code], [$file]);

        self::assertSame([], $outputs->paymentCodes($document));
        self::assertSame([], $outputs->electronicFiles($document));
        self::assertSame([0, 0], [$code->asked, $file->asked]);
    }

    public function testACreditNoteCarriesItsFileButNoPaymentCode(): void
    {
        $outputs = $this->outputs([new FixedPaymentCode('code')], [new FixedElectronicFile('file')]);
        $credit = self::issued(DocumentKind::CorrectionDocument, '-121.00');

        self::assertSame([], $outputs->paymentCodes($credit));
        self::assertCount(1, $outputs->electronicFiles($credit));
    }

    public function testADebitNoteAsksForWhatItAdds(): void
    {
        $outputs = $this->outputs([new FixedPaymentCode('code')], []);

        self::assertCount(1, $outputs->paymentCodes(self::issued(DocumentKind::CorrectionDocument, '121.00')));
    }

    public function testAnAdvanceInvoiceAsksForPaymentButCarriesNoFile(): void
    {
        $outputs = $this->outputs([new FixedPaymentCode('code')], [new FixedElectronicFile('file')]);
        $advance = self::issued(DocumentKind::Advance, '1210.00');

        self::assertCount(1, $outputs->paymentCodes($advance));
        self::assertSame([], $outputs->electronicFiles($advance));
    }

    public function testACountryWithoutTheDeprecatedOutputsAddsNothing(): void
    {
        $outputs = $this->outputs([new FixedPaymentCode('code')], [new FixedElectronicFile('file')]);

        self::assertCount(1, $outputs->paymentCodes($this->document()));
        self::assertCount(1, $outputs->electronicFiles($this->document()));
    }

    #[IgnoreDeprecations]
    public function testACountryWrittenForTheOldContractKeepsItsCodeAndFileAfterTheFormats(): void
    {
        $file = new ElectronicFile('invoice.xml', '<x/>', 'text/xml', 'old', 'xml');
        $outputs = $this->outputs([new FixedPaymentCode('code')], [new FixedElectronicFile('file')], new LegacyOutputCountry(new ExampleCountry(), 'OLD:1', $file));

        $codes = $outputs->paymentCodes($this->document());
        self::assertSame(['code', DocumentOutputs::COUNTRY], array_map(static fn (PaymentCode $code): string => $code->format, $codes));
        self::assertSame('OLD:1', $codes[1]->payload);
        self::assertSame([$file], \array_slice($outputs->electronicFiles($this->document()), 1));
        // The rules of the kind hold for it too.
        self::assertSame([], $outputs->paymentCodes(self::issued(DocumentKind::Invoice, '1210.00', trashed: true)));
        self::assertSame([], $outputs->electronicFiles(self::issued(DocumentKind::Advance, '1210.00')));
    }

    #[IgnoreDeprecations]
    public function testAnElectronicFileWithoutItsFormatIsAnEmbeddedIsdocFile(): void
    {
        $file = new ElectronicFile('invoice.isdoc', '<x/>', 'text/xml');

        self::assertSame(['isdoc', 'isdoc', true], [$file->format, $file->extension, $file->embed]);
    }

    /**
     * @param list<FixedPaymentCode>    $codes
     * @param list<FixedElectronicFile> $files
     */
    private function outputs(array $codes, array $files, ?InvoicingCountry $country = null): DocumentOutputs
    {
        return new DocumentOutputs(new InvoicingCountries([$country ?? new ExampleCountry()]), $codes, $files);
    }

    private function document(): IssuedDocument
    {
        return self::issued(DocumentKind::Invoice, '1210.00');
    }

    private static function issued(DocumentKind $kind, string $payable, bool $trashed = false): IssuedDocument
    {
        $money = static fn (string $amount): Money => Money::of($amount, Currency::of('CZK'));
        $party = static fn (string $name): DocumentParty => new DocumentParty($name, '12345679', '', new Address('Street 1', 'City', '100 00', 'CZ'), '', null, '', '', null, null);

        return new IssuedDocument(
            '019a0000-0000-7000-8000-000000000001',
            $kind,
            '20260001',
            VatRegime::Payer,
            TotalRounding::WholeUnit,
            Currency::of('CZK'),
            '1',
            $party('Customer'),
            $party('Issuer'),
            new \DateTimeImmutable('2026-10-31'),
            new \DateTimeImmutable('2026-10-31'),
            new \DateTimeImmutable('2026-11-14'),
            PaymentMethod::BankTransfer,
            'CZ6508000000192000145399',
            '20260001',
            '',
            '',
            '',
            '',
            '',
            DocumentLanguage::Czech,
            [],
            [],
            $money('1000.00'),
            $money('210.00'),
            $money($payable),
            $money('0.00'),
            $money($payable),
            $trashed,
        );
    }
}
