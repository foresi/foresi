<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Invoicing\Contract\Output;

use Foresi\Invoicing\Contract\IssuedDocument;
use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;

/**
 * A payment code a document can carry, such as SPAYD or the EPC QR code. A module
 * implements it and is tagged automatically; the priority of the tag
 * (#[AsTaggedItem(priority: …)]) orders the codes of a document, the first one
 * printed on its PDF. A country's own codes use 300, regional ones 200.
 *
 * Invoicing asks a format only for a document that asks for payment: never for one
 * in the trash, a credit note or a tax document on payment.
 *
 * @since module API 3.1
 */
#[AutoconfigureTag(self::TAG)]
interface PaymentCodeFormat
{
    public const string TAG = 'foresi.invoicing.payment_code_format';

    /** A stable key, such as "spayd" or "epc_qr"; another vendor's starts with its module, "acme_fleet_…". */
    public function key(): string;

    /** The code of the document, or null when the format does not apply (currency, payment method, no IBAN…). */
    public function for(IssuedDocument $document): ?PaymentCode;
}
