<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Country\Integration\Invoicing\Europe;

use Foresi\Invoicing\Contract\IssuedDocument;
use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;

/**
 * What a country adds to the unstructured remittance of a SEPA credit transfer, so
 * that its banks fill fields of their own from it. Internal to the Country module.
 */
#[AutoconfigureTag(self::TAG)]
interface RemittanceAddition
{
    public const string TAG = 'foresi.country.remittance_addition';

    /** The text to add after the document number, or null when the issuer is not of this country. */
    public function for(IssuedDocument $document): ?string;
}
