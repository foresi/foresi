<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Country\Integration\Invoicing\Europe;

use Foresi\Country\Domain\ContactPeppolAddress;
use Foresi\Country\Domain\PeppolScheme;
use Foresi\Invoicing\Contract\DocumentParty;
use Foresi\Invoicing\Contract\IssuedDocument;
use Foresi\Party\Contract\Field\ContactExtension;
use Foresi\Shared\Contract\Field\Fields;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * The Peppol addresses of a document's parties. The buyer's is what its contact holds
 * today, not what it held on the day of issue, so a customer who joins Peppol later
 * gets the file of an older document too. It asks for no signed-in person: Fields does
 * not, and the file is made in a worker and on the page of a link as well.
 */
final readonly class PeppolAddresses
{
    public function __construct(
        private Fields $fields,
        #[Autowire(param: 'country.peppol_seller_scheme')]
        private string $sellerScheme = '',
        #[Autowire(param: 'country.peppol_seller_id')]
        private string $sellerId = '',
    ) {
    }

    /**
     * The configured address, else the VAT number of the issuer in the scheme of its
     * country's VAT numbers.
     */
    public function seller(DocumentParty $issuer): ?PeppolAddress
    {
        return '' !== $this->sellerScheme
            ? PeppolAddress::of($this->sellerScheme, $this->sellerId)
            : PeppolAddress::of(PeppolScheme::ofVatNumber($issuer->address->countryCode), $issuer->vatId);
    }

    public function buyer(IssuedDocument $document): ?PeppolAddress
    {
        if (null === $document->customerId) {
            return null;
        }
        $scheme = $this->fields->value(ContactExtension::RECORD, $document->customerId, ContactPeppolAddress::SCHEME);
        $id = $this->fields->value(ContactExtension::RECORD, $document->customerId, ContactPeppolAddress::ID);

        return \is_string($scheme) && \is_string($id) && PeppolScheme::isKnown($scheme) ? PeppolAddress::of($scheme, $id) : null;
    }
}
