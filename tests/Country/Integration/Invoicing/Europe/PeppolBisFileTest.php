<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Tests\Country\Integration\Invoicing\Europe;

use Foresi\Country\Integration\Invoicing\Europe\InternationalUnitWords;
use Foresi\Country\Integration\Invoicing\Europe\PeppolAddresses;
use Foresi\Country\Integration\Invoicing\Europe\PeppolBisFile;
use Foresi\Country\Integration\Invoicing\Europe\PeppolBisWriter;
use Foresi\Country\Integration\Invoicing\Europe\UnitCodes;
use Foresi\Invoicing\Contract\DocumentParty;
use Foresi\Invoicing\Contract\ElectronicFile;
use Foresi\Invoicing\Contract\IssuedDocument;
use Foresi\Invoicing\Contract\TaxTreatment;
use Foresi\Party\Contract\Field\ContactExtension;
use Foresi\Party\Domain\Address;
use Foresi\Shared\Contract\Field\Fields;
use Foresi\Tests\Support\PeppolDocuments;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Which documents have a Peppol file: the addresses of both parties and the rules of
 * EN 16931 decide.
 */
final class PeppolBisFileTest extends TestCase
{
    public function testTheFileOfADocumentWhosePartiesHaveAnAddress(): void
    {
        $file = $this->file(PeppolDocuments::invoice());

        self::assertInstanceOf(ElectronicFile::class, $file);
        self::assertSame(['peppol-bis.xml', 'text/xml', 'peppol_bis', 'xml', true], [$file->name, $file->mime, $file->format, $file->extension, $file->embed]);
        self::assertStringContainsString('<cbc:EndpointID schemeID="9929">CZ12345695</cbc:EndpointID>', $file->content, 'the VAT number of the issuer, with its prefix');
        self::assertStringContainsString('<cbc:EndpointID schemeID="0088">1548079098355</cbc:EndpointID>', $file->content);
        self::assertSame('peppol_bis', $this->format()->key());
    }

    public function testEveryDocumentOfTheSchematronCheckHasAFile(): void
    {
        foreach (PeppolDocuments::all() as $name => $document) {
            self::assertInstanceOf(ElectronicFile::class, $this->file($document, 'outside-vat' === $name ? ['0088', '7300010000001'] : ['', '']), $name);
        }
    }

    public function testTheBuyersAddressIsReadFromTheContactToday(): void
    {
        $fields = $this->createMock(Fields::class);
        $fields->expects(self::exactly(2))->method('value')->willReturnCallback(static function (string $record, string $id, string $key): string {
            self::assertSame([ContactExtension::RECORD, PeppolDocuments::CUSTOMER], [$record, $id]);

            return match ($key) {
                'country_peppol_scheme' => '9930',
                'country_peppol_id' => ' DE 123456789 ',
                default => throw new \LogicException($key),
            };
        });

        $file = new PeppolBisFile(new PeppolAddresses($fields), $this->writer())->for(PeppolDocuments::invoice());

        self::assertStringContainsString('<cbc:EndpointID schemeID="9930">DE123456789</cbc:EndpointID>', $file->content ?? '');
    }

    /**
     * @return iterable<string, array{mixed, mixed}>
     */
    public static function noAddresses(): iterable
    {
        yield 'none' => [null, null];
        yield 'no scheme' => [null, '1548079098355'];
        yield 'no id' => ['0088', null];
        yield 'an id of spaces' => ['0088', '  '];
        yield 'a scheme the list has not' => ['0037', '1548079098355'];
        yield 'an id of other characters' => ['9929', '9929:CZ87654320'];
        yield 'an id that ends with a line break of its own' => ['9929', "CZ\u{0}"];
        yield 'an id that is too long' => ['0088', str_repeat('1', 131)];
    }

    #[DataProvider('noAddresses')]
    public function testNoFileWithoutABuyersAddress(mixed $scheme, mixed $id): void
    {
        self::assertNull($this->file(PeppolDocuments::invoice(), buyer: [$scheme, $id]));
    }

    public function testTheLongestIdIsTaken(): void
    {
        self::assertNotNull($this->file(PeppolDocuments::invoice(), buyer: ['0088', str_repeat('1', 130)]));
    }

    public function testNoFileForADocumentThatNamesNoContact(): void
    {
        self::assertNull($this->file(PeppolDocuments::document([PeppolDocuments::line('1', '1.00')], customerId: null)));
    }

    public function testNoFileWithoutASellersAddress(): void
    {
        $abroad = new DocumentParty('Example Firm', '12345695', 'US123456789', new Address('Street 1', 'City', '10001', 'US'), '', null, '', '', null, null);

        self::assertNull($this->file(PeppolDocuments::document([PeppolDocuments::line('1', '1.00')], issuer: $abroad)), 'the list has no scheme of its VAT numbers');
        self::assertNull($this->file(PeppolDocuments::outsideVat()), 'no VAT number');
        self::assertNotNull($this->file(PeppolDocuments::outsideVat(), ['0088', '7300010000001']), 'one of the configuration');
        self::assertNotNull($this->file(PeppolDocuments::document([PeppolDocuments::line('1', '1.00')], issuer: $abroad), ['9959', '123456789']));
    }

    public function testTheConfiguredSellersAddressComesFirst(): void
    {
        $file = $this->file(PeppolDocuments::invoice(), ['0088', '7300010000001']);

        self::assertStringContainsString('<cbc:EndpointID schemeID="0088">7300010000001</cbc:EndpointID>', $file->content ?? '');
        self::assertStringNotContainsString('schemeID="9929"', $file->content ?? '');
    }

    public function testNoFileWhenASupplyOutsideVatIsMixedWithAnother(): void
    {
        self::assertNull($this->file(PeppolDocuments::document([
            PeppolDocuments::line('1', '1000.00'),
            PeppolDocuments::line('1', '100.00', treatment: TaxTreatment::NotApplicable),
        ])), 'BR-O-11 to BR-O-14');
        self::assertNotNull($this->file(PeppolDocuments::document([
            PeppolDocuments::line('1', '1000.00', treatment: TaxTreatment::NotApplicable),
            PeppolDocuments::line('1', '100.00', treatment: TaxTreatment::NotApplicable),
        ])), 'outside VAT only');
    }

    public function testADocumentOutsideVatNeedsTheSellersRegistrationNumber(): void
    {
        foreach ([null, ' '] as $number) {
            self::assertNull($this->file(PeppolDocuments::outsideVat(PeppolDocuments::issuer(vatId: null, registrationNumber: $number)), ['0088', '7300010000001']), 'BR-CO-26');
        }
    }

    public function testAnyOtherDocumentNeedsTheSellersVatNumber(): void
    {
        foreach ([null, ''] as $vatId) {
            self::assertNull($this->file(PeppolDocuments::document([PeppolDocuments::line('1', '1.00')], issuer: PeppolDocuments::issuer(vatId: $vatId)), ['0088', '7300010000001']), 'BR-S-02');
        }
    }

    public function testAReverseChargeNeedsToIdentifyTheBuyer(): void
    {
        self::assertNull($this->file(PeppolDocuments::reverseCharge(PeppolDocuments::customer(vatId: null, registrationNumber: null))), 'BR-AE-02');
        self::assertNull($this->file(PeppolDocuments::reverseCharge(PeppolDocuments::customer(vatId: '', registrationNumber: ''))));
        self::assertNotNull($this->file(PeppolDocuments::reverseCharge(PeppolDocuments::customer(vatId: 'DE123456789', registrationNumber: null))));
        self::assertNotNull($this->file(PeppolDocuments::reverseCharge(PeppolDocuments::customer(vatId: null, registrationNumber: '87654320'))));
        self::assertNotNull($this->file(PeppolDocuments::document([PeppolDocuments::line('1', '1.00')], customer: PeppolDocuments::customer(vatId: null, registrationNumber: null))), 'another supply does not');
    }

    public function testNoFileForAnAmountOfThreeDecimals(): void
    {
        self::assertNull($this->file(PeppolDocuments::document([PeppolDocuments::line('1', '1.00')], currency: 'BHD')), 'UBL-DT-01');
    }

    public function testNoFileForADocumentThatOnlyDeductsAnAdvanceWithoutVat(): void
    {
        self::assertNull($this->file(PeppolDocuments::document([PeppolDocuments::line('1', '-1.00', treatment: TaxTreatment::NotApplicable, deducts: 'advance')])), 'BR-16');
    }

    /**
     * @param array{string, string} $seller the configured scheme and id
     * @param array{mixed, mixed}   $buyer  the scheme and id of the contact
     */
    private function file(IssuedDocument $document, array $seller = ['', ''], array $buyer = ['0088', '1548079098355']): ?ElectronicFile
    {
        return $this->format($seller, $buyer)->for($document);
    }

    /**
     * @param array{string, string} $seller
     * @param array{mixed, mixed}   $buyer
     */
    private function format(array $seller = ['', ''], array $buyer = [null, null]): PeppolBisFile
    {
        $fields = self::createStub(Fields::class);
        $fields->method('value')->willReturnCallback(static fn (string $record, string $id, string $key): mixed => $buyer['country_peppol_scheme' === $key ? 0 : 1]);

        return new PeppolBisFile(new PeppolAddresses($fields, ...$seller), $this->writer());
    }

    private function writer(): PeppolBisWriter
    {
        return new PeppolBisWriter(new UnitCodes([new InternationalUnitWords()]));
    }
}
