<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Country\Integration\Invoicing\CzechRepublic;

use Foresi\Invoicing\Contract\ElectronicFile;
use Foresi\Invoicing\Contract\IssuedDocument;
use Foresi\Invoicing\Contract\Output\ElectronicFileFormat;
use Symfony\Component\DependencyInjection\Attribute\AsTaggedItem;

/**
 * The ISDOC file of a Czech firm's invoice or corrective tax document, embedded in
 * its PDF. Invoicing asks for no other kind: an advance invoice and a tax document
 * on payment go without, as iDoklad sends them.
 */
#[AsTaggedItem(priority: 300)]
final readonly class IsdocFile implements ElectronicFileFormat
{
    public const string KEY = 'isdoc';

    public function __construct(private IsdocWriter $isdoc)
    {
    }

    public function key(): string
    {
        return self::KEY;
    }

    public function for(IssuedDocument $document): ?ElectronicFile
    {
        if ('CZ' !== $document->issuer->address->countryCode) {
            return null;
        }

        return new ElectronicFile('invoice.isdoc', $this->isdoc->write($document), 'text/xml', self::KEY, 'isdoc');
    }
}
