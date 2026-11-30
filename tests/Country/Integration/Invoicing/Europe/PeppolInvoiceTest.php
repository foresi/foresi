<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Tests\Country\Integration\Invoicing\Europe;

use Foresi\Invoicing\Application\DeductibleAdvances;
use Foresi\Invoicing\Application\DocumentOutputs;
use Foresi\Invoicing\Application\InvoicePdf;
use Foresi\Invoicing\Application\IssuedDocumentFactory;
use Foresi\Invoicing\Contract\DocumentKind;
use Foresi\Invoicing\Contract\DocumentLanguage;
use Foresi\Invoicing\Contract\ElectronicFile;
use Foresi\Invoicing\Contract\IssuedDocument;
use Foresi\Invoicing\Contract\VatRateKind;
use Foresi\Invoicing\Domain\Invoice;
use Foresi\Party\Contract\Field\ContactExtension;
use Foresi\Shared\Contract\Field\Fields;
use Foresi\Tests\Invoicing\Application\AdvanceTestCase;
use Foresi\Tests\Support\IsdocSchema;
use Foresi\Tests\Support\PdfTools;
use Foresi\Tests\Support\UblSchema;

/**
 * The Peppol file of documents as Invoicing issues them, beside the ISDOC file. Nobody
 * is signed in here, as in a background worker and on the page of a link.
 */
final class PeppolInvoiceTest extends AdvanceTestCase
{
    public function testAnIssuedDocumentNamesItsContact(): void
    {
        self::assertSame($this->customer->id(), $this->document($this->issue->issue($this->input()))->customerId);
    }

    public function testACustomerWithAPeppolAddressGetsTheFileBesideIsdoc(): void
    {
        $this->address('0088', '1548079098355');
        $files = $this->files($this->issue->issue($this->input([$this->line('1260.00'), $this->line('500.00', kind: VatRateKind::Reduced)])));

        self::assertSame(['isdoc' => 'invoice.isdoc', 'peppol_bis' => 'peppol-bis.xml'], array_map(static fn (ElectronicFile $file): string => $file->name, $files));
        IsdocSchema::assertValid($files['isdoc']->content);
        UblSchema::assertValid($files['peppol_bis']->content);
        self::assertStringContainsString('<cbc:EndpointID schemeID="9929">CZ12345695</cbc:EndpointID>', $files['peppol_bis']->content);
        self::assertStringContainsString('<cbc:EndpointID schemeID="0088">1548079098355</cbc:EndpointID>', $files['peppol_bis']->content);
        self::assertStringContainsString('unitCode="HUR"', $files['peppol_bis']->content, 'the words for units are wired');
    }

    public function testACustomerWithoutAnAddressGetsIsdocOnly(): void
    {
        $invoice = $this->issue->issue($this->input());
        self::assertSame(['isdoc'], array_keys($this->files($invoice)));

        $this->address('9929', null);
        self::assertSame(['isdoc'], array_keys($this->files($invoice)));
    }

    public function testAnAddressFilledLaterGivesAnOlderDocumentItsFile(): void
    {
        $invoice = $this->issue->issue($this->input());
        $this->address('9929', 'CZ87654320');

        self::assertSame(['isdoc', 'peppol_bis'], array_keys($this->files($invoice)));
    }

    public function testThePdfCarriesBothFilesAndIsStillNamedByIsdoc(): void
    {
        $this->address('9929', 'CZ87654320');
        $invoice = $this->issue->issue($this->input());

        $pdf = self::getContainer()->get(InvoicePdf::class)->render($this->document($invoice));

        self::assertSame($invoice->number().'-isdoc.pdf', $pdf->fileName);
        self::assertSame(['invoice.isdoc', 'peppol-bis.xml'], PdfTools::attachmentNames($pdf->bytes));
    }

    public function testACreditNoteHasAFile(): void
    {
        $this->address('9929', 'CZ87654320');
        $files = $this->files($this->correctionOf($this->issue->issue($this->input()), '-400.00'));

        self::assertSame(['isdoc', 'peppol_bis'], array_keys($files));
        UblSchema::assertValid($files['peppol_bis']->content);
        self::assertStringContainsString('<cbc:CreditNoteTypeCode>381</cbc:CreditNoteTypeCode>', $files['peppol_bis']->content);
        self::assertStringContainsString('<cbc:PayableAmount currencyID="CZK">484.00</cbc:PayableAmount>', $files['peppol_bis']->content);
    }

    public function testTheDeductedTaxDocumentOfAFinalInvoiceIsALine(): void
    {
        $this->address('9929', 'CZ87654320');
        $advance = $this->advance([$this->line('1000.00')]);
        $this->pay($advance, '1210.00');
        $lines = self::getContainer()->get(DeductibleAdvances::class)->for($this->customer->id(), null, DocumentLanguage::Czech)[0]->lines;
        $final = $this->issue->issue($this->input([$this->line('3000.00'), ...$lines], ['kind' => DocumentKind::Invoice]));

        $content = $this->files($final)['peppol_bis']->content;

        UblSchema::assertValid($content);
        self::assertStringContainsString('<cbc:LineExtensionAmount currencyID="CZK">-1000.00</cbc:LineExtensionAmount>', $content);
        self::assertStringContainsString('<cbc:PayableAmount currencyID="CZK">2420.00</cbc:PayableAmount>', $content);
        self::assertStringNotContainsString('PrepaidAmount', $content);
    }

    public function testAnAdvanceInvoiceHasNoFile(): void
    {
        $this->address('9929', 'CZ87654320');

        self::assertSame([], $this->files($this->advance()));
    }

    private function address(?string $scheme, ?string $id): void
    {
        $fields = self::getContainer()->get(Fields::class);
        $this->assertInstanceOf(Fields::class, $fields);
        $fields->write(ContactExtension::RECORD, $this->customer->id(), ['country_peppol_scheme' => $scheme, 'country_peppol_id' => $id]);
        $this->em->flush();
    }

    private function document(Invoice $invoice): IssuedDocument
    {
        return self::getContainer()->get(IssuedDocumentFactory::class)->of($invoice->id());
    }

    /**
     * @return array<string, ElectronicFile> by format
     */
    private function files(Invoice $invoice): array
    {
        return array_column(self::getContainer()->get(DocumentOutputs::class)->electronicFiles($this->document($invoice)), null, 'format');
    }
}
