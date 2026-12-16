<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Shared\Contract\Privacy;

/**
 * A kind of record a firm must keep for a period the law of its country sets,
 * whoever asks for its erasure (GDPR Art. 17(3)(b)). A country's
 * RetentionRules give the period of each; a personal data source names the
 * kind of each record it retains.
 *
 * @since module API 4.2
 */
enum RetainedDocument: string
{
    /** An issued invoice, credit note or other tax document the firm issued. */
    case IssuedInvoice = 'issued_invoice';
    /** A payment recorded against an issued or received document. */
    case Payment = 'payment';
    /** The record that an issued document was delivered, such as its send log. */
    case Delivery = 'delivery';
    /** A received invoice, receipt or other document of a supplier. */
    case ReceivedDocument = 'received_document';
    /** A movement or a statement of a bank account. */
    case BankMovement = 'bank_movement';
    /** A document signed by its parties, such as a contract. */
    case SignedDocument = 'signed_document';
    /** A tax record, such as a VAT period or a tax profile. */
    case TaxRecord = 'tax_record';
    /** A message a retained record was made from, such as the mail of a received document. */
    case SourceMessage = 'source_message';
}
