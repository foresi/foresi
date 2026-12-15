<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Invoicing\Application;

use Foresi\Invoicing\Contract\DocumentKind;
use Foresi\Invoicing\Contract\ElectronicFile;
use Foresi\Invoicing\Contract\InvoicingCountries;
use Foresi\Invoicing\Contract\IssuedDocument;
use Foresi\Invoicing\Contract\Output\ElectronicFileFormat;
use Foresi\Invoicing\Contract\Output\PaymentCode;
use Foresi\Invoicing\Contract\Output\PaymentCodeFormat;

/**
 * The payment codes and electronic files of a document: every registered format
 * that applies, in the order of its tag's priority. The rules of the kind are kept
 * here, so no format repeats them: a document in the trash carries nothing, one
 * that asks for no payment (a credit note, a tax document on payment) no payment
 * code, and only an invoice and a corrective tax document carry a file.
 *
 * The issuer's country is asked too, through the methods of InvoicingCountry that
 * module API 3.1 deprecated, so a country written for 3.0 keeps its code and file.
 */
final readonly class DocumentOutputs
{
    /** The format key of what a country gives through the deprecated methods. */
    public const string COUNTRY = 'country';

    /**
     * @param iterable<PaymentCodeFormat>    $paymentCodes
     * @param iterable<ElectronicFileFormat> $electronicFiles
     */
    public function __construct(
        private InvoicingCountries $countries,
        private iterable $paymentCodes,
        private iterable $electronicFiles,
    ) {
    }

    /**
     * @return list<PaymentCode>
     */
    public function paymentCodes(IssuedDocument $document): array
    {
        if ($document->trashed || !$document->asksForPayment()) {
            return [];
        }
        $codes = [];
        foreach ($this->paymentCodes as $format) {
            $code = $format->for($document);
            if ($code instanceof PaymentCode) {
                $codes[] = $code;
            }
        }
        $legacy = $this->countries->for($document->issuer->address->countryCode)->paymentCode($document);
        if (null !== $legacy && '' !== $legacy) {
            trigger_deprecation('foresi/invoicing', '3.1', 'InvoicingCountry::paymentCode() is deprecated; implement %s instead.', PaymentCodeFormat::class);
            $codes[] = new PaymentCode(self::COUNTRY, $legacy, 'QR');
        }

        return $codes;
    }

    /**
     * @return list<ElectronicFile>
     */
    public function electronicFiles(IssuedDocument $document): array
    {
        if ($document->trashed || !\in_array($document->kind, [DocumentKind::Invoice, DocumentKind::CorrectionDocument], true)) {
            return [];
        }
        $files = [];
        foreach ($this->electronicFiles as $format) {
            $file = $format->for($document);
            if ($file instanceof ElectronicFile) {
                $files[] = $file;
            }
        }
        $legacy = $this->countries->for($document->issuer->address->countryCode)->electronicFile($document);
        if ($legacy instanceof ElectronicFile) {
            trigger_deprecation('foresi/invoicing', '3.1', 'InvoicingCountry::electronicFile() is deprecated; implement %s instead.', ElectronicFileFormat::class);
            $files[] = $legacy;
        }

        return $files;
    }

    /**
     * The files the PDF/A-3 carries.
     *
     * @return list<ElectronicFile>
     */
    public function embeddedFiles(IssuedDocument $document): array
    {
        return array_values(array_filter($this->electronicFiles($document), static fn (ElectronicFile $file): bool => $file->embed));
    }
}
