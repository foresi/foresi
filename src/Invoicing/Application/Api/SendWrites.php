<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Invoicing\Application\Api;

use Foresi\Invoicing\Application\InvoiceSends;
use Foresi\Invoicing\Application\InvoiceStore;
use Foresi\Invoicing\Application\InvoicingAccess;
use Foresi\Invoicing\Application\InvoicingNotAllowed;
use Foresi\Invoicing\Application\SendDraft;
use Foresi\Invoicing\Application\SendInvoice;
use Foresi\Invoicing\Application\SendRecipient;
use Foresi\Invoicing\Application\SendRefused;
use Foresi\Invoicing\Application\SendRequest;
use Foresi\Invoicing\Application\UnknownInvoice;
use Foresi\Invoicing\Domain\Invoice;
use Foresi\Invoicing\Domain\InvoiceSend;

/**
 * Sales documents e-mailed over the API and MCP, and their sends read, by the use
 * case of the send dialog. The owners and members of the organisation only,
 * checked here, so REST and MCP refuse a guest alike; the screen checks it in its
 * controller, and the daily run of recurring invoices sends without a person.
 *
 * What the dialog leaves to the person is fixed here: the recipients must be
 * addresses of the customer's contact, and an invoice that went out or waits to
 * is refused unless a resend is asked for, both checked by SendInvoice, the second
 * under the lock of the invoice. What is left out comes as the dialog opens: the
 * ticked addresses, the firm's template and the copy to the firm.
 */
final readonly class SendWrites
{
    private const string UUID = '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/Di';

    /** What the data or the installation does not allow now: 409, with a message for agents. */
    private const array CONFLICTS = [
        SendRefused::TRASHED => ['trashed', 'The document is in the trash; restore it with foresi_restore_invoice first.'],
        SendRefused::ALREADY_SENT => ['already_sent', 'The document was e-mailed already or waits to be; foresi_list_invoice_sends shows its sends. Send resend true only when the person wants it e-mailed again.'],
        SendRefused::NO_SERVER => ['no_mail_server', 'The firm has no mail server, so Foresi sends no e-mail; an owner sets one up in Foresi among the e-mail settings of the firm. When the customer got the document another way, mark it sent with foresi_mark_invoice_sent.'],
        SendRefused::NO_LINK_PAGE => ['no_link_page', 'This installation runs without its screens, so it has no page where the customer would open the document, and nothing is e-mailed. When the customer got the document another way, mark it sent with foresi_mark_invoice_sent.'],
        SendRefused::LOCAL_LINK_BASE => ['local_link_base', 'The address of this installation (DEFAULT_URI) is a local one the customer could not open, so nothing is e-mailed; its operator sets the public address.'],
        SendRefused::INSECURE_LINK_BASE => ['insecure_link_base', 'The address of this installation (DEFAULT_URI) is not https, so nothing is e-mailed; its operator sets an https address.'],
        SendRefused::UNDRAWABLE => ['undrawable', 'The PDF of the document cannot be drawn, such as for a firm in a country Foresi has no invoicing rules for.'],
    ];

    public function __construct(
        private InvoicingAccess $access,
        private InvoiceStore $store,
        private InvoiceSends $sends,
        private SendDraft $drafts,
        private SendInvoice $sending,
    ) {
    }

    /**
     * @throws InvoicingRefused nothing is stored and nothing queued
     */
    public function send(SendInvoiceInput $input): InvoiceSend
    {
        $this->allowed();
        $invoice = $this->invoice($input->invoiceId);
        // Read before the draft, whose reading of the document may start the session over.
        $id = $invoice->id();
        $draft = $this->drafts->for($invoice);
        $ticked = static fn (string $field): array => array_values(array_map(
            static fn (SendRecipient $recipient): string => $recipient->address,
            array_filter($draft->recipients, static fn (SendRecipient $recipient): bool => $recipient->checked && $field === $recipient->field),
        ));
        try {
            return $this->sending->send(new SendRequest(
                $id,
                $input->to ?? $ticked(SendRecipient::TO),
                $input->cc ?? $ticked(SendRecipient::CC),
                true,
                $input->subject ?? $draft->subject,
                $input->text ?? $draft->body,
                contactOnly: true,
                firstOnly: !$input->resend,
            ));
        } catch (SendRefused $refused) {
            throw $this->refusal($refused, $input->cc ?? []);
        }
    }

    /**
     * @return list<InvoiceSend> oldest first
     *
     * @throws InvoicingRefused
     */
    public function sends(string $invoiceId): array
    {
        $this->allowed();

        return $this->sends->ofInvoice($this->invoice($invoiceId));
    }

    /**
     * @param list<string> $cc the addresses sent for a copy, to tell which field an address came in
     */
    private function refusal(SendRefused $refused, array $cc): InvoicingRefused
    {
        $field = \in_array($refused->details[0] ?? null, $cc, true) ? 'cc' : 'to';

        return match ($refused->reason) {
            SendRefused::NO_RECIPIENT => InvoicingRefused::unreadable($refused->reason, 'to', 'There is no address to send to: the customer\'s contact has no address for invoices, so name one of its addresses in to.'),
            SendRefused::BAD_ADDRESS => InvoicingRefused::unreadable('recipient_invalid', $field, 'An address is not a valid e-mail address.'),
            SendRefused::NOT_OF_CONTACT => InvoicingRefused::unreadable($refused->reason, $field, 'Every address must be one the customer\'s contact holds; leave to and cc out to use its addresses for invoices.'),
            SendRefused::TOO_MANY_RECIPIENTS => InvoicingRefused::unreadable($refused->reason, 'to', \sprintf('At most %d addresses in to and cc together.', InvoiceSend::MAX_RECIPIENTS)),
            SendRefused::BAD_SUBJECT => InvoicingRefused::unreadable('subject_invalid', 'subject', 'The subject must not be blank or hold a line break or {link}.'),
            SendRefused::RATE_LIMITED => InvoicingRefused::rateLimited('Too many documents were sent in a short while, by this person or on the whole installation; try again later.', $refused),
            default => $this->conflict($refused),
        };
    }

    private function conflict(SendRefused $refused): InvoicingRefused
    {
        [$reason, $message] = self::CONFLICTS[$refused->reason] ?? [$refused->reason, $refused->getMessage()];

        return InvoicingRefused::conflict($reason, $message, $refused);
    }

    private function allowed(): void
    {
        try {
            $this->access->denyUnlessStaff();
        } catch (InvoicingNotAllowed $denied) {
            throw InvoicingRefused::forbidden($denied);
        }
    }

    private function invoice(string $id): Invoice
    {
        if (1 !== preg_match(self::UUID, $id)) {
            throw InvoicingRefused::unreadable('id_invalid', 'invoiceId', 'The id must be a UUID, as the read tools return it.');
        }
        try {
            return $this->store->get(strtolower($id));
        } catch (UnknownInvoice $unknown) {
            throw InvoicingRefused::notFound($unknown);
        }
    }
}
