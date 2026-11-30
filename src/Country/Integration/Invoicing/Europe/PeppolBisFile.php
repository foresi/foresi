<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Country\Integration\Invoicing\Europe;

use Foresi\Invoicing\Contract\DocumentLine;
use Foresi\Invoicing\Contract\ElectronicFile;
use Foresi\Invoicing\Contract\IssuedDocument;
use Foresi\Invoicing\Contract\Output\ElectronicFileFormat;
use Symfony\Component\DependencyInjection\Attribute\AsTaggedItem;

/**
 * The Peppol BIS Billing 3.0 file of a document whose customer has a Peppol address.
 * The file only: sending it over the Peppol network is an access point's work.
 */
#[AsTaggedItem(priority: 200)]
final readonly class PeppolBisFile implements ElectronicFileFormat
{
    public const string KEY = 'peppol_bis';
    public const string NAME = 'peppol-bis.xml';

    public function __construct(private PeppolAddresses $addresses, private PeppolBisWriter $writer)
    {
    }

    public function key(): string
    {
        return self::KEY;
    }

    public function for(IssuedDocument $document): ?ElectronicFile
    {
        if (!$this->isEligible($document)) {
            return null;
        }
        $seller = $this->addresses->seller($document->issuer);
        $buyer = $seller instanceof PeppolAddress ? $this->addresses->buyer($document) : null;
        if (!$seller instanceof PeppolAddress || !$buyer instanceof PeppolAddress) {
            return null;
        }

        return new ElectronicFile(self::NAME, $this->writer->write($document, $seller, $buyer), 'text/xml', self::KEY, 'xml');
    }

    /**
     * Whether the document can meet the rules of EN 16931 and BIS at all: it has a line
     * (BR-16) and no amount of three decimals (UBL-DT-01). One with a supply outside
     * VAT holds nothing else (BR-O-11 to BR-O-14) and names no VAT number (BR-O-02), so
     * its seller needs a registration number (BR-CO-26); any other names the seller's
     * VAT number (BR-S-02, BR-Z-02, BR-E-02, BR-AE-02), and one with a reverse charge
     * the buyer's VAT or registration number too (BR-AE-02).
     */
    private function isEligible(IssuedDocument $document): bool
    {
        $categories = array_unique(array_map(static fn (DocumentLine $line): string => VatCategory::of($line, $document->regime)->value, PeppolBisWriter::supplied($document)));
        if ([] === $categories || 2 < $document->currency->minorUnits()) {
            return false;
        }
        if (\in_array(VatCategory::NotSubject->value, $categories, true)) {
            return 1 === \count($categories) && $this->isGiven($document->issuer->registrationNumber);
        }
        if (!$this->isGiven($document->issuer->vatId)) {
            return false;
        }

        return !\in_array(VatCategory::ReverseCharge->value, $categories, true)
            || $this->isGiven($document->customer->vatId) || $this->isGiven($document->customer->registrationNumber);
    }

    private function isGiven(?string $value): bool
    {
        return null !== $value && '' !== trim($value);
    }
}
