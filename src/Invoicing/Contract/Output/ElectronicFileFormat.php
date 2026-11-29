<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Invoicing\Contract\Output;

use Foresi\Invoicing\Contract\ElectronicFile;
use Foresi\Invoicing\Contract\IssuedDocument;
use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;

/**
 * A machine-readable file a document can carry, such as ISDOC or Peppol BIS
 * Billing 3.0. A module implements it and is tagged automatically; the priority of
 * the tag orders the files, the first embedded one naming the PDF. A country's own
 * formats use 300, regional ones 200.
 *
 * Invoicing asks a format only for an invoice or a corrective tax document that is
 * not in the trash: an advance invoice and a tax document on payment carry none.
 *
 * @since module API 3.1
 */
#[AutoconfigureTag(self::TAG)]
interface ElectronicFileFormat
{
    public const string TAG = 'foresi.invoicing.electronic_file_format';

    /** A stable key, such as "isdoc" or "peppol_bis"; another vendor's starts with its module. */
    public function key(): string;

    /** The file of the document, or null when the format does not apply. */
    public function for(IssuedDocument $document): ?ElectronicFile;
}
