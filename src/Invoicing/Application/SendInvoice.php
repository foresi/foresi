<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Invoicing\Application;

use Foresi\Audit\Application\AuditActor;
use Foresi\Identity\Application\UserRepository;
use Foresi\Identity\Contract\StaffCheck;
use Foresi\Invoicing\Contract\InvoicingCountries;
use Foresi\Invoicing\Contract\Output\PaymentCode;
use Foresi\Invoicing\Contract\UnsupportedCountry;
use Foresi\Invoicing\Domain\FirmMailServer;
use Foresi\Invoicing\Domain\Invoice;
use Foresi\Invoicing\Domain\InvoiceSend;
use Foresi\Invoicing\Domain\LinkAudience;
use Foresi\Invoicing\Domain\SendPurpose;
use Foresi\Party\Application\PartyDetails;
use Foresi\Party\Contract\RestrictedContacts;
use Foresi\Party\Domain\PartyEmail;
use Foresi\Shared\Application\ConflictRetry;
use Foresi\Shared\Application\TransactionalWork;
use Foresi\Shared\Domain\Id;
use Foresi\Shared\Domain\Money;
use Psr\Clock\ClockInterface;

/**
 * Queues an invoice for sending. Everything the customer will get is decided here,
 * in the request, so a refusal shows at once and the mail is what the dialog
 * showed: the PDF is drawn and kept, the recipients are fixed. The subject and body
 * come filled in, as the dialog showed them, so the only token left is {link},
 * where the worker puts the link; braces in a customer's name or a description
 * stay as they are. The worker only delivers.
 *
 * Without the screens there is no page for a link to open, so the worker attaches
 * the PDF kept here instead, and {link} names the attachment.
 *
 * A customer whose contact is restricted on a person's erasure request gets
 * nothing, whoever sends: the firm keeps the invoice, not the right to mail them.
 *
 * The PDF of a reminder asks for what is still owed, so a part-paid invoice is
 * reminded of what is left, in the QR code too.
 *
 * The PDF is drawn outside the transaction; inside, under the lock of the invoice,
 * which recording a payment takes as well, the invoice must still be the one
 * drawn, owe what was drawn for a reminder, and not be in the trash, and the file
 * and the row are written. The message is queued after the commit, since a
 * synchronous transport would otherwise deliver inside the transaction.
 */
final readonly class SendInvoice
{
    private const int DRAWING_ROUNDS = 3;
    private const string CONTROL = '/[\x00-\x1F\x7F\x{85}\x{2028}\x{2029}]/u';

    public function __construct(
        private IssuedDocumentFactory $documents,
        private InvoiceStore $store,
        private InvoiceSends $sends,
        private MailServers $servers,
        private InvoicePdf $pdf,
        private SentFiles $files,
        private LinkTokens $tokens,
        private DocumentLinks $links,
        private SendLimits $limits,
        private InvoiceSendQueue $queue,
        private InvoiceBalances $balances,
        private InvoicingCountries $countries,
        private FirmInvoicingSettings $settings,
        private UserRepository $users,
        private StaffCheck $staff,
        private AuditActor $actor,
        private TransactionalWork $work,
        private ConflictRetry $retry,
        private ClockInterface $clock,
        private DocumentOutputs $outputs,
        private PartyDetails $contacts,
        private RestrictedContacts $restricted,
    ) {
    }

    /**
     * @return InvoiceSend the send as stored, queued
     *
     * @throws SendRefused    nothing is stored and nothing queued
     * @throws UnknownInvoice
     */
    public function send(SendRequest $request): InvoiceSend
    {
        $this->checkRestricted($request->invoiceId);
        [$to, $cc] = $this->recipients($request);
        if ($request->contactOnly) {
            $this->checkContact($request->invoiceId, [...$to, ...$cc]);
        }
        $this->checkText($request);
        // Without the screens the document goes attached, with no link to check (ADR 0061).
        if ($this->links->served() && !$this->links->allowed()) {
            throw new SendRefused(SendRefused::LOCAL_LINK_BASE);
        }
        if ($this->links->served() && !$this->links->secure()) {
            throw new SendRefused(SendRefused::INSECURE_LINK_BASE);
        }
        $userId = $this->actor->userId();
        $limited = false;
        for ($round = 0; $round < self::DRAWING_ROUNDS; ++$round) {
            $owed = $this->owed($request);
            $document = $this->documents->of($request->invoiceId, $owed);
            $invoice = $this->store->get($request->invoiceId);
            if ($document->trashed) {
                throw new SendRefused(SendRefused::TRASHED);
            }
            if (!$this->servers->get() instanceof FirmMailServer) {
                throw new SendRefused(SendRefused::NO_SERVER);
            }
            if (!$limited && !$this->limits->take($userId)) {
                throw new SendRefused(SendRefused::RATE_LIMITED);
            }
            $limited = true;
            try {
                $pdf = $this->pdf->render($document)->bytes;
                // What the page shows for paying, as the PDF shows it.
                $country = $this->countries->for($document->issuer->address->countryCode);
            } catch (UndrawableDocument|UnsupportedCountry) {
                throw new SendRefused(SendRefused::UNDRAWABLE);
            }
            // A credit note asks for no payment, so its link shows neither the account nor the QR code.
            $payment = !$document->asksForPayment() || null === $document->bankAccount ? [null, []] : [$country->domesticAccount($document->bankAccount), $this->outputs->paymentCodes($document)];
            // On behalf of someone, the copy goes to them only while they still work here.
            $copyUser = $userId ?? (null !== $request->onBehalfOf && $this->staff->isStaffMember($request->onBehalfOf) ? $request->onBehalfOf : null);
            $user = null === $copyUser ? null : $this->users->findById($copyUser);
            // Nothing is filled in: no value is passed, so every token stays as written.
            $text = new MailText();
            $subject = $text->render($request->subject, [], true);
            $body = $text->render($request->body, [], false);
            $contact = trim($this->settings->get()->contactEmail());
            $copyTo = $request->copyToMe ? ('' !== $contact ? $contact : $user?->email()) : null;
            if (null !== $copyTo && !$this->isAddress($copyTo)) {
                $copyTo = null;
            }

            $send = $this->store($request, $invoice->version(), $owed, $to, $cc, $copyTo, $subject, $body, $userId, $pdf, $payment);
            if ($send instanceof InvoiceSend) {
                $this->queue->deliver($send->id());

                return $send;
            }
        }

        throw new \RuntimeException('The invoice kept changing while it was drawn for sending.');
    }

    /**
     * What a reminder asks for: what is still owed. Null for any other send, which asks for the whole payable.
     */
    private function owed(SendRequest $request): ?Money
    {
        return SendPurpose::Reminder === $request->purpose ? $this->balances->outstanding([$request->invoiceId])[$request->invoiceId] : null;
    }

    /**
     * @param Money|null                        $drawnOwed what the PDF of a reminder was drawn to ask for
     * @param list<string>                      $to
     * @param list<string>                      $cc
     * @param array{?string, list<PaymentCode>} $payment   the domestic account and the payment codes
     *
     * @return InvoiceSend|null null when the invoice, or what it owes, changed since it was drawn, so it is drawn again
     */
    private function store(SendRequest $request, int $drawnVersion, ?Money $drawnOwed, array $to, array $cc, ?string $copyTo, string $subject, string $body, ?string $userId, string $pdf, array $payment): ?InvoiceSend
    {
        $id = Id::generate();
        try {
            return $this->retry->run(fn (): ?InvoiceSend => $this->work->run(function () use ($request, $drawnVersion, $drawnOwed, $to, $cc, $copyTo, $subject, $body, $userId, $pdf, $payment, $id): ?InvoiceSend {
                $invoice = $this->store->lock($request->invoiceId);
                if ($invoice->isTrashed()) {
                    throw new SendRefused(SendRefused::TRASHED);
                }
                // Under the lock of the invoice, so a second run waits and then sees the first one's step;
                // the unique key catches anything that came past it, and the retry lands here again.
                if (null !== $request->reminderStep && $this->sends->hasReminderStep($invoice, $request->reminderStep)) {
                    throw new SendRefused(SendRefused::REMINDER_TAKEN);
                }
                // Under the same lock, so of two first sends at once the second sees the first queued.
                if ($request->firstOnly && ($this->sends->hasQueued($invoice) || $this->sends->hasGoneOut($invoice))) {
                    throw new SendRefused(SendRefused::ALREADY_SENT);
                }
                if ($invoice->version() !== $drawnVersion || $this->owed($request)?->minor() !== $drawnOwed?->minor()) {
                    return null;
                }
                $key = $this->files->store($id, $pdf);
                $send = $this->queued($id, $invoice, $to, $cc, $copyTo, $subject, $body, $userId, $key, hash('sha256', $pdf), $payment, $request);
                $this->sends->add($send);

                return $send;
            }));
        } catch (\Throwable $failure) {
            // The file of a send that was never stored.
            $this->files->remove($id);

            throw $failure;
        }
    }

    /**
     * @param list<string>                      $to
     * @param list<string>                      $cc
     * @param array{?string, list<PaymentCode>} $payment
     */
    private function queued(string $id, Invoice $invoice, array $to, array $cc, ?string $copyTo, string $subject, string $body, ?string $userId, string $key, string $sha256, array $payment, SendRequest $request): InvoiceSend
    {
        return InvoiceSend::queue(
            $id,
            $invoice,
            $to,
            $cc,
            $copyTo,
            $subject,
            $body,
            $userId,
            \DateTimeImmutable::createFromInterface($this->clock->now()),
            $this->tokens->hash($this->tokens->token($id, LinkAudience::Customer)),
            null === $copyTo ? null : $this->tokens->hash($this->tokens->token($id, LinkAudience::Copy)),
            $key,
            $sha256,
            $payment[0],
            $payment[1],
            $request->purpose,
            $request->reminderStep,
        );
    }

    /**
     * Blank entries are dropped and repeats kept once; an address in To is not
     * repeated in Cc.
     *
     * @return array{list<string>, list<string>}
     */
    private function recipients(SendRequest $request): array
    {
        $to = $this->addresses($request->to, []);
        $cc = $this->addresses($request->cc, $to);
        if ([] === $to) {
            throw new SendRefused(SendRefused::NO_RECIPIENT);
        }
        if (\count($to) + \count($cc) > InvoiceSend::MAX_RECIPIENTS) {
            throw new SendRefused(SendRefused::TOO_MANY_RECIPIENTS);
        }

        return [$to, $cc];
    }

    /**
     * @param list<string> $typed
     * @param list<string> $taken
     *
     * @return list<string>
     */
    private function addresses(array $typed, array $taken): array
    {
        $seen = array_map(mb_strtolower(...), $taken);
        $addresses = [];
        foreach ($typed as $address) {
            // Only spaces are trimmed: a line break must refuse, not vanish.
            $address = trim($address, ' ');
            if ('' === $address) {
                continue;
            }
            if (!$this->isAddress($address)) {
                throw new SendRefused(SendRefused::BAD_ADDRESS, [$address]);
            }
            if (!\in_array(mb_strtolower($address), $seen, true)) {
                $seen[] = mb_strtolower($address);
                $addresses[] = $address;
            }
        }

        return $addresses;
    }

    /**
     * Every address must be one the customer's contact holds, of any purpose, or
     * the one the document copied from it, as the dialog offers that one too.
     *
     * @param list<string> $addresses
     *
     * @throws UnknownInvoice
     */
    private function checkContact(string $invoiceId, array $addresses): void
    {
        $invoice = $this->store->get($invoiceId);
        $known = array_map(static fn (PartyEmail $email): string => mb_strtolower($email->address()), $this->contacts->emails($invoice->customerParty()));
        $known[] = mb_strtolower(trim($invoice->customer()->email ?? ''));
        foreach ($addresses as $address) {
            if (!\in_array(mb_strtolower($address), $known, true)) {
                throw new SendRefused(SendRefused::NOT_OF_CONTACT, [$address]);
            }
        }
    }

    /**
     * @throws SendRefused    when the customer's contact is restricted today
     * @throws UnknownInvoice
     */
    private function checkRestricted(string $invoiceId): void
    {
        $customer = $this->store->get($invoiceId)->customerParty()->id();
        if ([] !== $this->restricted->of([$customer], \DateTimeImmutable::createFromInterface($this->clock->now()))) {
            throw new SendRefused(SendRefused::CONTACT_RESTRICTED);
        }
    }

    private function checkText(SendRequest $request): void
    {
        $subject = trim($request->subject, ' ');
        if ('' === $subject || mb_strlen($subject) > InvoiceSend::MAX_SUBJECT || 1 === preg_match(self::CONTROL, $subject) || str_contains($subject, '{'.MailVariables::LINK.'}')) {
            throw new SendRefused(SendRefused::BAD_SUBJECT);
        }
        if (mb_strlen($request->body) > InvoiceSend::MAX_BODY) {
            throw new SendRefused(SendRefused::BAD_BODY);
        }
    }

    /**
     * Every address comes here without spaces around it; anything else trim() would
     * take off is a control character, which refuses the address.
     */
    private function isAddress(string $address): bool
    {
        return PartyEmail::isValid($address) && 1 !== preg_match(self::CONTROL, $address);
    }
}
