<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Invoicing\Application\Api;

use Foresi\Invoicing\Domain\InvoiceSend;
use Foresi\Shared\Contract\Operation\Field;
use Foresi\Shared\Contract\Operation\Operation;

/**
 * E-mails a sales document to its customer with a link to it, as the send dialog
 * does, to addresses of the customer's contact only.
 */
#[Operation(
    name: 'invoices.send',
    method: 'POST',
    path: '/api/v1/invoices/{invoiceId}/send',
    tool: 'foresi_send_invoice',
    scope: 'invoice_sends:write',
    title: 'Send an invoice by e-mail',
    description: 'E-mails a sales document to its customer from the firm\'s mail server, with a link where the customer opens and downloads it; the firm gets a copy. It cannot be undone: once it is queued the mail leaves. Ask the person first and name the recipients, the subject and the text to them. to and cc take addresses the customer\'s contact holds and nothing else (recipient_not_of_contact): its addresses for invoices go to to and those for a copy to cc when left out. subject and text are the firm\'s template in the language of the document when left out; {link} in the text marks where the link goes, and the link is added at the end when the text has none; the subject must not hold it. On an installation without its screens there is no page to link to: the PDF goes attached instead, {link} names the attached file and nothing is added at the end. The answer is the send, queued; follow it with foresi_list_invoice_sends, and once it went out the invoice counts as sent. An invoice that was e-mailed already or waits to be is refused (already_sent) unless resend is true. Refused also without a mail server (no_mail_server), on an installation whose address the customer could not open (local_link_base, insecure_link_base), for a document in the trash (trashed) and when too many were sent in a short while (rate_limited). The idempotency_key is required: send the same key when you retry, never a new one.',
    status: 202,
    destructive: true,
    response: 'InvoiceSend',
    staffOnly: true,
    requiresIdempotencyKey: true,
)]
final readonly class SendInvoiceInput
{
    /**
     * @param list<string>|null $to
     * @param list<string>|null $cc
     */
    public function __construct(
        #[Field('The id of the sales document, as foresi_search_invoices returns it.', format: 'uuid')]
        public string $invoiceId,
        #[Field('The addresses the mail goes to, each one the customer\'s contact holds; its addresses for invoices when left out.', items: 'string')]
        public ?array $to = null,
        #[Field('The addresses that get a copy, each one the customer\'s contact holds; its addresses for a copy when left out. Send an empty list for none.', items: 'string')]
        public ?array $cc = null,
        #[Field('The subject; the firm\'s template in the language of the document when left out.', maxLength: InvoiceSend::MAX_SUBJECT)]
        public ?string $subject = null,
        #[Field('The text of the mail, Markdown, with {link} where the link goes; the firm\'s template in the language of the document when left out.', maxLength: InvoiceSend::MAX_BODY)]
        public ?string $text = null,
        #[Field('Whether to send an invoice that was e-mailed already or waits to be; false by default, which refuses it (already_sent).')]
        public bool $resend = false,
    ) {
    }
}
