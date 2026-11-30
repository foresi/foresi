<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Tests\Country\Integration\Invoicing\Europe;

use Foresi\Country\Integration\Invoicing\CzechRepublic\CzechUnitWords;
use Foresi\Country\Integration\Invoicing\Europe\InternationalUnitWords;
use Foresi\Country\Integration\Invoicing\Europe\PeppolAddress;
use Foresi\Country\Integration\Invoicing\Europe\PeppolBisWriter;
use Foresi\Country\Integration\Invoicing\Europe\UnitCodes;
use Foresi\Invoicing\Contract\DocumentKind;
use Foresi\Invoicing\Contract\DocumentParty;
use Foresi\Invoicing\Contract\IssuedDocument;
use Foresi\Invoicing\Contract\PaymentMethod;
use Foresi\Invoicing\Contract\VatRegime;
use Foresi\Tests\Support\PeppolDocuments;
use Foresi\Tests\Support\UblSchema;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The Peppol BIS Billing 3.0 file of a document. bin/validate-peppol checks the same
 * documents against the Schematron rules, which PHP cannot run.
 */
final class PeppolBisWriterTest extends TestCase
{
    private const string TOTAL = '/*/cac:LegalMonetaryTotal/cbc:';
    private const string SUBTOTAL = '/*/cac:TaxTotal/cac:TaxSubtotal';

    /**
     * @return iterable<string, array{IssuedDocument}>
     */
    public static function documents(): iterable
    {
        foreach (PeppolDocuments::all() as $name => $document) {
            yield $name => [$document];
        }
    }

    #[DataProvider('documents')]
    public function testValidatesAgainstTheSchema(IssuedDocument $document): void
    {
        UblSchema::assertValid($this->xml($document));
    }

    #[DataProvider('documents')]
    public function testEveryDocumentMeetsTheSumsAndTheRulesOfItsElements(IssuedDocument $document): void
    {
        $path = $this->path($document);

        self::assertSame(0, $this->found($path, '//*[not(*) and normalize-space(.) = ""]'), 'PEPPOL-EN16931-R008');
        self::assertSame(0, $this->found($path, '//@currencyID[. != "'.$document->currency->code().'"]'), 'PEPPOL-EN16931-R051');
        $lines = $path->evaluate('sum(/*/cac:InvoiceLine/cbc:LineExtensionAmount | /*/cac:CreditNoteLine/cbc:LineExtensionAmount)');
        self::assertEqualsWithDelta($lines, $this->number($path, self::TOTAL.'LineExtensionAmount'), 0.001, 'BR-CO-10');
        self::assertEqualsWithDelta($lines, $this->number($path, self::TOTAL.'TaxExclusiveAmount'), 0.001, 'BR-CO-13');
        $vat = $this->number($path, '/*/cac:TaxTotal/cbc:TaxAmount');
        self::assertEqualsWithDelta($path->evaluate('sum('.self::SUBTOTAL.'/cbc:TaxAmount)'), $vat, 0.001, 'BR-CO-14');
        $inclusive = $this->number($path, self::TOTAL.'TaxInclusiveAmount');
        self::assertEqualsWithDelta($this->number($path, self::TOTAL.'TaxExclusiveAmount') + $vat, $inclusive, 0.001, 'BR-CO-15');
        $payable = $inclusive - $this->number($path, self::TOTAL.'PrepaidAmount') + $this->number($path, self::TOTAL.'PayableRoundingAmount');
        self::assertEqualsWithDelta($payable, $this->number($path, self::TOTAL.'PayableAmount'), 0.001, 'BR-CO-16');
        foreach ($this->nodes($path, '/*/cac:InvoiceLine | /*/cac:CreditNoteLine') as $line) {
            self::assertEqualsWithDelta(
                $this->number($path, 'cbc:InvoicedQuantity | cbc:CreditedQuantity', $line) * $this->number($path, 'cac:Price/cbc:PriceAmount', $line),
                $this->number($path, 'cbc:LineExtensionAmount', $line), 0.006, 'PEPPOL-EN16931-R120 allows 0.02',
            );
            self::assertGreaterThanOrEqual(0, $this->number($path, 'cac:Price/cbc:PriceAmount', $line), 'BR-27');
        }
    }

    /**
     * The schema itself is checked, or a missing check would look like a pass.
     */
    public function testTheSchemaRefusesABrokenDocument(): void
    {
        $xml = $this->xml(PeppolDocuments::invoice());
        $broken = str_replace('<cbc:ID>20260007</cbc:ID>', '', $xml);

        self::assertNotSame($xml, $broken);
        self::assertNotSame([], UblSchema::errors($broken));
    }

    public function testAnInvoiceNamesTheSpecificationAndItself(): void
    {
        $xml = $this->xml(PeppolDocuments::invoice());
        $path = $this->path(PeppolDocuments::invoice());

        self::assertStringStartsWith('<?xml version="1.0" encoding="UTF-8"?>', $xml);
        self::assertStringContainsString("\n  <cbc:ID>", $xml, 'a person can read it');
        self::assertSame(1, substr_count($xml, 'xmlns:cac='), 'declared once, on the root');
        self::assertSame(1, substr_count($xml, 'xmlns:cbc='));
        self::assertStringContainsString("\n  <cac:OrderReference>", $xml);
        self::assertSame('urn:oasis:names:specification:ubl:schema:xsd:Invoice-2', $path->document->documentElement?->namespaceURI);
        self::assertSame('Invoice', $path->document->documentElement->localName);
        self::assertSame([
            'CustomizationID' => 'urn:cen.eu:en16931:2017#compliant#urn:fdc:peppol.eu:2017:poacc:billing:3.0',
            'ProfileID' => 'urn:fdc:peppol.eu:2017:poacc:billing:01:1.0',
            'ID' => '20260007',
            'IssueDate' => '2026-11-01',
            'DueDate' => '2026-11-15',
            'InvoiceTypeCode' => '380',
            'Note' => "Before\nDescription\nAfter",
            'TaxPointDate' => '2026-10-31',
            'DocumentCurrencyCode' => 'CZK',
        ], $this->children($path, '/*/cbc:*'));
        self::assertSame(0, $this->found($path, '//cac:BillingReference'));
        self::assertSame(0, $this->found($path, '//cbc:TaxCurrencyCode'));
    }

    public function testThePartiesAreTheFrozenOnes(): void
    {
        $path = $this->path(PeppolDocuments::invoice());
        $seller = '/*/cac:AccountingSupplierParty/cac:Party/';
        $buyer = '/*/cac:AccountingCustomerParty/cac:Party/';

        self::assertSame(['9929', 'CZ12345695'], [$this->text($path, $seller.'cbc:EndpointID/@schemeID'), $this->text($path, $seller.'cbc:EndpointID')]);
        self::assertSame(['0088', '1548079098355'], [$this->text($path, $buyer.'cbc:EndpointID/@schemeID'), $this->text($path, $buyer.'cbc:EndpointID')]);
        self::assertSame(['StreetName' => 'Example Street 1', 'CityName' => 'Example City', 'PostalZone' => '100 00', 'IdentificationCode' => 'CZ'], $this->children($path, $seller.'cac:PostalAddress//cbc:*'));
        self::assertSame(['StreetName' => 'Customer Street 2', 'CityName' => 'Customer City', 'PostalZone' => '200 00', 'IdentificationCode' => 'CZ'], $this->children($path, $buyer.'cac:PostalAddress//cbc:*'));
        self::assertSame(['CompanyID' => 'CZ12345695', 'ID' => 'VAT'], $this->children($path, $seller.'cac:PartyTaxScheme//cbc:*'));
        self::assertSame(['CompanyID' => 'CZ87654320', 'ID' => 'VAT'], $this->children($path, $buyer.'cac:PartyTaxScheme//cbc:*'));
        self::assertSame(['RegistrationName' => 'Example Firm s.r.o.', 'CompanyID' => '12345695', 'CompanyLegalForm' => 'Example register, entry C 1'], $this->children($path, $seller.'cac:PartyLegalEntity/cbc:*'));
        self::assertSame(['RegistrationName' => 'Example Customer a.s.', 'CompanyID' => '87654320'], $this->children($path, $buyer.'cac:PartyLegalEntity/cbc:*'));
        self::assertSame(['Telephone' => '+420 000 000 001', 'ElectronicMail' => 'firm@example.com'], $this->children($path, $seller.'cac:Contact/cbc:*'));
        self::assertSame(['Telephone' => '+420 000 000 000', 'ElectronicMail' => 'billing@example.com'], $this->children($path, $buyer.'cac:Contact/cbc:*'));
    }

    public function testAPartyWithoutDataHasNoElementsForIt(): void
    {
        $path = $this->path(PeppolDocuments::all()['bare-parties']);
        $buyer = '/*/cac:AccountingCustomerParty/cac:Party/';

        self::assertSame(['IdentificationCode' => 'DE'], $this->children($path, $buyer.'cac:PostalAddress//cbc:*'));
        self::assertSame(['RegistrationName' => 'Example Person'], $this->children($path, $buyer.'cac:PartyLegalEntity/cbc:*'));
        self::assertSame(0, $this->found($path, '//cac:Contact'));
        self::assertSame(0, $this->found($path, $buyer.'cac:PartyTaxScheme'));
    }

    public function testAContactMayHoldAPhoneOrAMailAlone(): void
    {
        $customer = PeppolDocuments::customer();
        $phone = new DocumentParty($customer->name, null, null, $customer->address, '', null, '+420 000 000 009', '', null, null);
        $mail = new DocumentParty($customer->name, null, null, $customer->address, '', 'only@example.com', '', '', null, null);
        $contact = '/*/cac:AccountingCustomerParty/cac:Party/cac:Contact/cbc:*';
        $lines = [PeppolDocuments::line('1', '1.00')];

        self::assertSame(['Telephone' => '+420 000 000 009'], $this->children($this->path(PeppolDocuments::document($lines, customer: $phone)), $contact));
        self::assertSame(['ElectronicMail' => 'only@example.com'], $this->children($this->path(PeppolDocuments::document($lines, customer: $mail)), $contact));
    }

    public function testALineOfAnInvoice(): void
    {
        $path = $this->path(PeppolDocuments::invoice());

        self::assertSame(1, $this->found($path, '//cac:InvoiceLine'));
        self::assertSame([
            'ID' => '1',
            'InvoicedQuantity' => '2',
            'LineExtensionAmount' => '1000.00',
        ], $this->children($path, '//cac:InvoiceLine/cbc:*'));
        self::assertSame('HUR', $this->text($path, '//cbc:InvoicedQuantity/@unitCode'));
        self::assertSame('Work', $this->text($path, '//cac:Item/cbc:Name'));
        self::assertSame(['ID' => 'VAT', 'Percent' => '21.00'], $this->children($path, '//cac:ClassifiedTaxCategory//cbc:*'), 'the last ID is the scheme\'s');
        self::assertSame('S', $this->text($path, '//cac:ClassifiedTaxCategory/cbc:ID'));
        self::assertSame(['PriceAmount' => '500.00'], $this->children($path, '//cac:Price//cbc:*'));
    }

    public function testLinesAreNumberedInTheirOrder(): void
    {
        $path = $this->path(PeppolDocuments::all()['two-rates']);

        self::assertSame(['1', '2', '3'], $this->texts($path, '//cac:InvoiceLine/cbc:ID'));
        self::assertSame(['21.00', '12.00', '21.00'], $this->texts($path, '//cac:ClassifiedTaxCategory/cbc:Percent'));
    }

    public function testEveryRateHasOneSubtotal(): void
    {
        $path = $this->path(PeppolDocuments::all()['two-rates']);

        self::assertSame(['1020.02', '99.99'], $this->texts($path, self::SUBTOTAL.'/cbc:TaxableAmount'));
        self::assertSame(['214.20', '12.00'], $this->texts($path, self::SUBTOTAL.'/cbc:TaxAmount'));
        self::assertSame(['21.00', '12.00'], $this->texts($path, self::SUBTOTAL.'/cac:TaxCategory/cbc:Percent'));
        self::assertSame(['S', 'S'], $this->texts($path, self::SUBTOTAL.'/cac:TaxCategory/cbc:ID'));
        self::assertSame(['VAT', 'VAT'], $this->texts($path, self::SUBTOTAL.'/cac:TaxCategory/cac:TaxScheme/cbc:ID'));
        self::assertSame('226.20', $this->text($path, '/*/cac:TaxTotal/cbc:TaxAmount'));
        self::assertSame(0, $this->found($path, '//cbc:TaxExemptionReason'), 'BR-S-10');
    }

    public function testACreditNoteStatesItsAmountsPositiveAndNamesItsInvoice(): void
    {
        $path = $this->path(PeppolDocuments::creditNote());

        self::assertSame('urn:oasis:names:specification:ubl:schema:xsd:CreditNote-2', $path->document->documentElement?->namespaceURI);
        self::assertSame('CreditNote', $path->document->documentElement->localName);
        self::assertSame([
            'CustomizationID' => 'urn:cen.eu:en16931:2017#compliant#urn:fdc:peppol.eu:2017:poacc:billing:3.0',
            'ProfileID' => 'urn:fdc:peppol.eu:2017:poacc:billing:01:1.0',
            'ID' => 'O720260001',
            'IssueDate' => '2026-11-01',
            'TaxPointDate' => '2026-10-31',
            'CreditNoteTypeCode' => '381',
            'Note' => 'Returned goods',
            'DocumentCurrencyCode' => 'CZK',
        ], $this->children($path, '/*/cbc:*'));
        self::assertSame(['ID' => '20260001', 'IssueDate' => '2026-10-01'], $this->children($path, '/*/cac:BillingReference/cac:InvoiceDocumentReference/cbc:*'));
        self::assertSame(['2', '1000.00', '500.00'], [$this->text($path, '//cac:CreditNoteLine/cbc:CreditedQuantity'), $this->text($path, '//cac:CreditNoteLine/cbc:LineExtensionAmount'), $this->text($path, '//cac:Price/cbc:PriceAmount')]);
        self::assertSame('HUR', $this->text($path, '//cbc:CreditedQuantity/@unitCode'));
        self::assertSame(['1000.00', '210.00'], [$this->text($path, self::SUBTOTAL.'/cbc:TaxableAmount'), $this->text($path, self::SUBTOTAL.'/cbc:TaxAmount')]);
        self::assertSame('210.00', $this->text($path, '/*/cac:TaxTotal/cbc:TaxAmount'));
        self::assertSame(['LineExtensionAmount' => '1000.00', 'TaxExclusiveAmount' => '1000.00', 'TaxInclusiveAmount' => '1210.00', 'PayableAmount' => '1210.00'], $this->children($path, '/*/cac:LegalMonetaryTotal/cbc:*'));
        self::assertSame(0, $this->found($path, '//cac:PaymentMeans'), 'it asks for no payment');
        self::assertSame(0, $this->found($path, '//cac:InvoiceLine'));
    }

    public function testAnAddedLineOfACreditNoteIsBelowZero(): void
    {
        $path = $this->path(PeppolDocuments::all()['credit-note-with-an-added-line']);

        self::assertSame(['2', '-1'], $this->texts($path, '//cbc:CreditedQuantity'));
        self::assertSame(['2000.00', '-300.00'], $this->texts($path, '//cac:CreditNoteLine/cbc:LineExtensionAmount'));
        self::assertSame(['1000.00', '300.00'], $this->texts($path, '//cbc:PriceAmount'));
        self::assertSame('0.30', $this->text($path, self::TOTAL.'PayableRoundingAmount'));
        self::assertSame('2057.30', $this->text($path, self::TOTAL.'PayableAmount'));
    }

    public function testACorrectionAboveZeroIsADebitNote(): void
    {
        $path = $this->path(PeppolDocuments::debitNote());

        self::assertSame('383', $this->text($path, '/*/cbc:InvoiceTypeCode'));
        self::assertSame('20260001', $this->text($path, '//cac:InvoiceDocumentReference/cbc:ID'));
        self::assertSame('484.00', $this->text($path, self::TOTAL.'PayableAmount'));
        self::assertSame('30', $this->text($path, '//cbc:PaymentMeansCode'));
        self::assertSame('383', $this->text($this->path(PeppolDocuments::all()['correction-of-nothing-to-pay']), '/*/cbc:InvoiceTypeCode'));
    }

    public function testACorrectionOfATaxDocumentOnPaymentNamesIt(): void
    {
        $path = $this->path(PeppolDocuments::all()['correction-of-a-tax-document-on-payment']);

        self::assertSame('381', $this->text($path, '/*/cbc:CreditNoteTypeCode'));
        self::assertSame('D820260001', $this->text($path, '//cac:InvoiceDocumentReference/cbc:ID'));
    }

    public function testACorrectionWithoutItsDocumentIsAMistakeOfTheCode(): void
    {
        $this->expectException(\LogicException::class);
        $this->expectExceptionMessageIsOrContains('A corrective tax document names the document it corrects.');

        $this->xml(PeppolDocuments::document([PeppolDocuments::line('-1', '1.00')], kind: DocumentKind::CorrectionDocument));
    }

    /**
     * @return iterable<string, array{string, list<string>, list<string>, list<string>, list<string>}>
     */
    public static function categories(): iterable
    {
        yield 'reverse charge' => ['reverse-charge', ['AE'], ['0.00'], ['VATEX-EU-AE'], ['Reverse charge']];
        yield 'exempt' => ['exempt', ['E'], ['0.00'], [], ['Exempt from VAT']];
        yield 'zero rate' => ['zero-rate', ['Z'], ['0.00'], [], []];
        yield 'outside VAT' => ['outside-vat', ['O'], [], ['VATEX-EU-O'], ['Not subject to VAT']];
        yield 'every one' => ['every-category', ['S', 'Z', 'AE', 'E'], ['21.00', '0.00', '0.00', '0.00'], ['VATEX-EU-AE'], ['Reverse charge', 'Exempt from VAT']];
    }

    /**
     * @param list<string> $categories
     * @param list<string> $percents
     * @param list<string> $codes
     * @param list<string> $reasons
     */
    #[DataProvider('categories')]
    public function testTheVatCategory(string $case, array $categories, array $percents, array $codes, array $reasons): void
    {
        $path = $this->path(PeppolDocuments::all()[$case]);

        self::assertSame($categories, $this->texts($path, '//cac:ClassifiedTaxCategory/cbc:ID'));
        self::assertSame($percents, $this->texts($path, '//cac:ClassifiedTaxCategory/cbc:Percent'));
        self::assertSame($categories, $this->texts($path, '//cac:TaxCategory/cbc:ID'));
        self::assertSame($percents, $this->texts($path, '//cac:TaxCategory/cbc:Percent'));
        self::assertSame($codes, $this->texts($path, '//cac:TaxCategory/cbc:TaxExemptionReasonCode'));
        self::assertSame($reasons, $this->texts($path, '//cac:TaxCategory/cbc:TaxExemptionReason'));
    }

    public function testADocumentOutsideVatNamesNoVatNumberAndNoTaxPoint(): void
    {
        foreach (['outside-vat', 'outside-vat-of-a-payer'] as $case) {
            self::assertSame(0, $this->found($this->path(PeppolDocuments::all()[$case]), '//cac:PartyTaxScheme'), 'BR-O-02');
        }
        self::assertSame(0, $this->found($this->path(PeppolDocuments::outsideVat()), '//cbc:TaxPointDate'));
        self::assertSame('12345695', $this->text($this->path(PeppolDocuments::outsideVat()), '/*/cac:AccountingSupplierParty//cac:PartyLegalEntity/cbc:CompanyID'), 'BR-CO-26');
    }

    public function testADeductedTaxDocumentIsALineBelowZeroPerRate(): void
    {
        $path = $this->path(PeppolDocuments::taxedDeposit());

        self::assertSame(['1', '1', '-1', '-1'], $this->texts($path, '//cbc:InvoicedQuantity'));
        self::assertSame(['1000.00', '500.00', '-400.00', '-100.00'], $this->texts($path, '//cac:InvoiceLine/cbc:LineExtensionAmount'));
        self::assertSame(['1000.00', '500.00', '400.00', '100.00'], $this->texts($path, '//cbc:PriceAmount'));
        self::assertSame(['600.00', '400.00'], $this->texts($path, self::SUBTOTAL.'/cbc:TaxableAmount'));
        self::assertSame(['126.00', '48.00'], $this->texts($path, self::SUBTOTAL.'/cbc:TaxAmount'));
        self::assertSame(['LineExtensionAmount' => '1000.00', 'TaxExclusiveAmount' => '1000.00', 'TaxInclusiveAmount' => '1174.00', 'PayableAmount' => '1174.00'], $this->children($path, '/*/cac:LegalMonetaryTotal/cbc:*'));
    }

    public function testADeductedAdvanceWithoutVatIsThePrepaidAmount(): void
    {
        $path = $this->path(PeppolDocuments::untaxedDeposit());

        self::assertSame(1, $this->found($path, '//cac:InvoiceLine'));
        self::assertSame(['S'], $this->texts($path, '//cac:TaxCategory/cbc:ID'));
        self::assertSame([
            'LineExtensionAmount' => '1000.00',
            'TaxExclusiveAmount' => '1000.00',
            'TaxInclusiveAmount' => '1210.00',
            'PrepaidAmount' => '600.50',
            'PayableRoundingAmount' => '0.50',
            'PayableAmount' => '610.00',
        ], $this->children($path, '/*/cac:LegalMonetaryTotal/cbc:*'));
    }

    public function testADocumentSettledByDeductionsAsksForNoPayment(): void
    {
        $settled = $this->path(PeppolDocuments::all()['settled-by-deposits']);
        $overpaid = $this->path(PeppolDocuments::all()['overpaid-by-deposits']);

        self::assertSame('0.00', $this->text($settled, self::TOTAL.'PayableAmount'));
        self::assertSame('-290.00', $this->text($overpaid, self::TOTAL.'PayableAmount'));
        self::assertSame(0, $this->found($settled, '//cac:PaymentMeans'));
        self::assertSame(0, $this->found($overpaid, '//cac:PaymentMeans'));
    }

    public function testRoundingIsItsOwnAmount(): void
    {
        $up = $this->path(PeppolDocuments::all()['rounding-up']);
        $down = $this->path(PeppolDocuments::all()['rounding-down']);

        self::assertSame(['1524.60', '0.40', '1525.00'], [$this->text($up, self::TOTAL.'TaxInclusiveAmount'), $this->text($up, self::TOTAL.'PayableRoundingAmount'), $this->text($up, self::TOTAL.'PayableAmount')]);
        self::assertSame(['1210.45', '-0.45', '1210.00'], [$this->text($down, self::TOTAL.'TaxInclusiveAmount'), $this->text($down, self::TOTAL.'PayableRoundingAmount'), $this->text($down, self::TOTAL.'PayableAmount')]);
    }

    public function testADiscountIsInThePriceWithTheOneBeforeIt(): void
    {
        $path = $this->path(PeppolDocuments::discount());

        self::assertSame(['PriceAmount' => '900.00', 'ChargeIndicator' => 'false', 'Amount' => '100.00', 'BaseAmount' => '1000.00'], $this->children($path, '//cac:Price//cbc:*'));
        self::assertSame('1800.00', $this->text($path, '//cac:InvoiceLine/cbc:LineExtensionAmount'));
        self::assertSame(['CZK', 'CZK', 'CZK'], $this->texts($path, '//cac:Price//@currencyID'));
    }

    public function testADiscountOfAPriceWithVatIsInThePriceOnly(): void
    {
        self::assertSame(['PriceAmount' => '900.00'], $this->children($this->path(PeppolDocuments::all()['discount-of-a-price-with-vat']), '//cac:Price//cbc:*'));
    }

    public function testAWholeDiscountMakesThePriceZero(): void
    {
        $path = $this->path(PeppolDocuments::all()['whole-discount']);

        self::assertSame(['PriceAmount' => '0.00', 'ChargeIndicator' => 'false', 'Amount' => '500.00', 'BaseAmount' => '500.00'], $this->children($path, '//cac:InvoiceLine[2]/cac:Price//cbc:*'));
    }

    public function testADiscountThatLowersNothingIsNotWritten(): void
    {
        $path = $this->path(PeppolDocuments::document([PeppolDocuments::line('1', '0.01', price: '0.01', discount: '10')]));

        self::assertSame(['PriceAmount' => '0.01'], $this->children($path, '//cac:Price//cbc:*'));
    }

    public function testAPriceThatWouldMissTheAmountIsTheQuotient(): void
    {
        self::assertSame(['PriceAmount' => '8.26446'], $this->children($this->path(PeppolDocuments::largeQuantity()), '//cac:Price//cbc:*'));
        $path = $this->path(PeppolDocuments::document([PeppolDocuments::line('3', '3.33', price: '4.00', discount: '17', net: '10.00')]));
        self::assertSame(['PriceAmount' => '3.333333333333'], $this->children($path, '//cac:Price//cbc:*'), 'without the price before, which would not add up exactly');
        $yen = $this->path(PeppolDocuments::document([PeppolDocuments::line('3', '3.00', net: '10.00')], currency: 'JPY'));
        self::assertSame(['PriceAmount' => '3.333333333333'], $this->children($yen, '//cac:Price//cbc:*'));
    }

    public function testTheLargestQuantityAndAmountFit(): void
    {
        $path = $this->path(PeppolDocuments::document([PeppolDocuments::line('999999999.9999', '1000.00', rate: '0', net: '999999999999.99', vat: '0.00')]));

        self::assertEqualsWithDelta(999999999999.99, 999999999.9999 * $this->number($path, '//cbc:PriceAmount'), 0.02);
    }

    public function testANegativePriceIsANegativeQuantity(): void
    {
        $path = $this->path(PeppolDocuments::all()['negative-price']);

        self::assertSame(['1', '-1'], $this->texts($path, '//cbc:InvoicedQuantity'));
        self::assertSame(['1000.00', '100.00'], $this->texts($path, '//cbc:PriceAmount'));
        self::assertSame('0.3333', $this->text($this->path(PeppolDocuments::all()['fraction-of-a-unit']), '//cbc:InvoicedQuantity'));
        self::assertSame('100.00', $this->text($this->path(PeppolDocuments::all()['fraction-of-a-unit']), '//cbc:PriceAmount'));
    }

    public function testALineOfNothingKeepsItsQuantityPositive(): void
    {
        $path = $this->path(PeppolDocuments::document([PeppolDocuments::line('-10', '0.00'), PeppolDocuments::line('0', '5.00')]));

        self::assertSame(['10', '0'], $this->texts($path, '//cbc:InvoicedQuantity'));
        self::assertSame(['0.00', '5.00'], $this->texts($path, '//cbc:PriceAmount'));
    }

    public function testHowToPay(): void
    {
        $payment = '/*/cac:PaymentMeans/descendant::cbc:*';

        self::assertSame(['PaymentMeansCode' => '30', 'PaymentID' => '20260007', 'ID' => PeppolDocuments::IBAN], $this->children($this->path(PeppolDocuments::invoice()), $payment));
        self::assertSame('58', $this->text($this->path(PeppolDocuments::all()['euro']), '//cbc:PaymentMeansCode'));
        self::assertSame(['PaymentMeansCode' => '10', 'PaymentID' => '20260007'], $this->children($this->path(PeppolDocuments::all()['cash']), $payment));
        self::assertSame(['PaymentMeansCode' => '48', 'PaymentID' => '20260007'], $this->children($this->path(PeppolDocuments::all()['card']), $payment));
        self::assertSame(0, $this->found($this->path(PeppolDocuments::all()['no-account']), '//cac:PaymentMeans'), 'BR-61');
    }

    public function testACashDocumentWithAnAccountNamesNone(): void
    {
        $path = $this->path(PeppolDocuments::document([PeppolDocuments::line('1', '1.00')], method: PaymentMethod::Cash));

        self::assertSame(0, $this->found($path, '//cac:PayeeFinancialAccount'));
    }

    public function testTheAccountIsWrittenWithoutSpacesAndTheNumberStandsInForASymbol(): void
    {
        $path = $this->path(PeppolDocuments::document([PeppolDocuments::line('1', '0.01', rate: '0')], iban: ' cz65 0800 0000 1920 0014 5399', variableSymbol: ''));

        self::assertSame('CZ6508000000192000145399', $this->text($path, '//cac:PayeeFinancialAccount/cbc:ID'));
        self::assertSame('20260007', $this->text($path, '//cbc:PaymentID'));
        self::assertSame('99', $this->text($this->path(PeppolDocuments::document([PeppolDocuments::line('1', '1.00')], variableSymbol: '99')), '//cbc:PaymentID'));
    }

    public function testTheOrderNumberOrTheOwnNumberIsTheOrderReference(): void
    {
        self::assertSame('PO-1', $this->text($this->path(PeppolDocuments::invoice()), '/*/cac:OrderReference/cbc:ID'));
        self::assertSame('20260007', $this->text($this->path(PeppolDocuments::all()['no-order-number']), '/*/cac:OrderReference/cbc:ID'));
        self::assertSame('20260007', $this->text($this->path(PeppolDocuments::document([PeppolDocuments::line('1', '1.00')], order: '  ')), '/*/cac:OrderReference/cbc:ID'));
    }

    public function testATextLosesWhatXmlDoesNotAllow(): void
    {
        $path = $this->path(PeppolDocuments::all()['awkward-text']);

        self::assertSame(['A&B <b>ř</b> second line', '20260007'], $this->texts($path, '//cac:Item/cbc:Name'), 'BR-25: a line is never without a name');
        self::assertSame(['C62', 'C62'], $this->texts($path, '//cbc:InvoicedQuantity/@unitCode'));
    }

    public function testBlankTextsAreLeftOut(): void
    {
        $path = $this->path(PeppolDocuments::document([PeppolDocuments::line('1', '1.00', text: "\n Work ")], order: ' PO-2 ', texts: ['', ' ', 'After ']));

        self::assertSame('After', $this->text($path, '/*/cbc:Note'));
        self::assertSame('PO-2', $this->text($path, '/*/cac:OrderReference/cbc:ID'));
        self::assertSame('Work', $this->text($path, '//cac:Item/cbc:Name'));
        $blank = $this->path(PeppolDocuments::document([PeppolDocuments::line('1', '1.00', text: ' ')], texts: [' ', '', '']));
        self::assertSame(0, $this->found($blank, '/*/cbc:Note'));
        self::assertSame('20260007', $this->text($blank, '//cac:Item/cbc:Name'));
    }

    public function testEverySupplyOfAFirmThatChargesNoVatIsOutsideIt(): void
    {
        $path = $this->path(PeppolDocuments::document([PeppolDocuments::line('1', '1.00', rate: '0')], regime: VatRegime::NonPayer));

        self::assertSame(['O'], $this->texts($path, '//cac:ClassifiedTaxCategory/cbc:ID'));
    }

    public function testAmountsFollowTheMinorUnitsOfTheCurrency(): void
    {
        $path = $this->path(PeppolDocuments::all()['yen']);

        self::assertSame('1210', $this->text($path, self::TOTAL.'PayableAmount'));
        self::assertSame('JPY', $this->text($path, '/*/cbc:DocumentCurrencyCode'));
    }

    private function xml(IssuedDocument $document): string
    {
        $seller = PeppolAddress::of('9929', 'CZ12345695');
        $buyer = PeppolAddress::of('0088', '1548079098355');
        self::assertInstanceOf(PeppolAddress::class, $seller);
        self::assertInstanceOf(PeppolAddress::class, $buyer);

        return new PeppolBisWriter(new UnitCodes([new InternationalUnitWords(), new CzechUnitWords()]))->write($document, $seller, $buyer);
    }

    private function path(IssuedDocument $document): \DOMXPath
    {
        $dom = new \DOMDocument();
        self::assertTrue($dom->loadXML($this->xml($document)));
        $path = new \DOMXPath($dom);
        $path->registerNamespace('cac', 'urn:oasis:names:specification:ubl:schema:xsd:CommonAggregateComponents-2');
        $path->registerNamespace('cbc', 'urn:oasis:names:specification:ubl:schema:xsd:CommonBasicComponents-2');

        return $path;
    }

    private function text(\DOMXPath $path, string $query): string
    {
        return $this->texts($path, $query)[0] ?? '';
    }

    /**
     * @return list<string>
     */
    private function texts(\DOMXPath $path, string $query): array
    {
        $texts = [];
        foreach ($this->nodes($path, $query) as $node) {
            $texts[] = $node->textContent;
        }

        return $texts;
    }

    /**
     * @return array<string, string> the text by the local name
     */
    private function children(\DOMXPath $path, string $query): array
    {
        $texts = [];
        foreach ($this->nodes($path, $query) as $node) {
            $texts[(string) $node->localName] = $node->textContent;
        }

        return $texts;
    }

    private function found(\DOMXPath $path, string $query): int
    {
        return \count($this->nodes($path, $query));
    }

    private function number(\DOMXPath $path, string $query, ?\DOMNode $context = null): float
    {
        $nodes = $path->query($query, $context);
        self::assertInstanceOf(\DOMNodeList::class, $nodes);

        $node = $nodes->item(0);

        return $node instanceof \DOMNode ? (float) $node->textContent : 0.0;
    }

    /**
     * @return list<\DOMNode>
     */
    private function nodes(\DOMXPath $path, string $query): array
    {
        $nodes = $path->query($query);
        self::assertInstanceOf(\DOMNodeList::class, $nodes);

        return array_values(array_filter(iterator_to_array($nodes), static fn (mixed $node): bool => $node instanceof \DOMNode));
    }
}
