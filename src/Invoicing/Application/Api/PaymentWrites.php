<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Invoicing\Application\Api;

use Foresi\Invoicing\Application\AdvanceDocuments;
use Foresi\Invoicing\Application\AdvanceTaxation;
use Foresi\Invoicing\Application\AllocationRequest;
use Foresi\Invoicing\Application\CancelPayment;
use Foresi\Invoicing\Application\InvoicePayments;
use Foresi\Invoicing\Application\InvoiceStore;
use Foresi\Invoicing\Application\InvoicingAccess;
use Foresi\Invoicing\Application\InvoicingCountries;
use Foresi\Invoicing\Application\InvoicingNotAllowed;
use Foresi\Invoicing\Application\PaymentRefused;
use Foresi\Invoicing\Application\PaymentRequest;
use Foresi\Invoicing\Application\RecordPayment;
use Foresi\Invoicing\Application\UnknownInvoice;
use Foresi\Invoicing\Application\UnknownPayment;
use Foresi\Invoicing\Application\UnsupportedCountry;
use Foresi\Invoicing\Contract\DocumentKind;
use Foresi\Invoicing\Contract\PaymentMethod;
use Foresi\Invoicing\Domain\Invoice;
use Foresi\Invoicing\Domain\PaymentSource;
use Foresi\Party\Application\InstanceFirm;
use Foresi\Shared\Domain\Currency;
use Foresi\Shared\Domain\Money;
use Psr\Clock\ClockInterface;

/**
 * The payments of sales invoices written over the API and MCP: recorded on one
 * invoice and cancelled, by the use cases the Pay dialog and the invoice's
 * panel use. The owners and members of the organisation only, checked here, so
 * REST and MCP refuse a guest alike; the screen checks it in its controller, and
 * the bank's matching records payments without a person. An overpayment is
 * refused unless asked for, under the lock of the invoice, so a retried full
 * payment is never recorded twice. What the use cases refuse leaves as
 * InvoicingRefused, with the reason of PaymentRefused.
 */
final readonly class PaymentWrites
{
    private const string UUID = '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/Di';

    public function __construct(
        private InvoicingAccess $access,
        private InvoiceStore $store,
        private InvoicePayments $payments,
        private RecordPayment $record,
        private CancelPayment $cancelling,
        private AdvanceDocuments $documents,
        private AdvanceTaxation $taxation,
        private InvoicingCountries $countries,
        private InstanceFirm $instanceFirm,
        private ClockInterface $clock,
    ) {
    }

    /**
     * @throws InvoicingRefused nothing is stored
     */
    public function record(RecordPaymentInput $input): RecordedPayment
    {
        $this->allowed();
        $invoice = $this->invoice($input->invoiceId);
        // The declaration lists the methods and the length of the note, so the surfaces checked them.
        $method = null === $input->method ? $invoice->paymentMethod() : PaymentMethod::from($input->method);
        $receivedOn = null === $input->receivedOn ? $this->today() : $this->date($input->receivedOn);
        $amount = null === $input->amount ? $this->remaining($invoice) : $this->amount($input->amount, $invoice->currency());
        try {
            $payment = $this->record->record(new PaymentRequest(
                $receivedOn,
                $amount,
                $method,
                PaymentSource::Manual,
                null,
                $input->note ?? '',
                [new AllocationRequest($invoice->id(), $amount)],
                allowOverpayment: $input->allowOverpayment,
            ));
        } catch (PaymentRefused $refused) {
            throw $this->refusal($refused);
        }
        if (DocumentKind::Advance !== $invoice->kind()) {
            return new RecordedPayment($payment->id());
        }
        $documentId = $this->documents->taxDocumentOf($invoice->id(), $payment->id());
        if (null === $documentId) {
            return new RecordedPayment($payment->id(), taxDocumentWaiting: $this->taxation->of($this->store->get($invoice->id()))->arises);
        }

        return new RecordedPayment($payment->id(), $documentId, $this->store->get($documentId)->number());
    }

    /**
     * @throws InvoicingRefused nothing is changed
     */
    public function cancel(CancelPaymentInput $input): CancelledPayment
    {
        $this->allowed();
        $id = $this->id($input->paymentId, 'paymentId');
        try {
            $payment = $this->payments->get($id);
        } catch (UnknownPayment $unknown) {
            throw InvoicingRefused::unknownPayment($unknown);
        }
        if ($payment->isCancelled()) {
            throw InvoicingRefused::conflict(PaymentRefused::CANCELLED, 'The payment is cancelled already.');
        }
        if (PaymentSource::BankMovement === $payment->source()) {
            throw InvoicingRefused::conflict('bank_matched', 'The payment was matched from a bank movement: undo the match on the bank screen in Foresi, which puts the movement back among the unmatched ones.');
        }
        $documents = $this->documents->taxDocumentsOfPayment($id);
        $this->cancelling->cancel($id);

        return new CancelledPayment($id, array_map(function (string $documentId): array {
            $document = $this->store->get($documentId);

            return ['id' => $documentId, 'number' => $document->number(), 'trashed' => $document->isTrashed()];
        }, $documents));
    }

    private function refusal(PaymentRefused $refused): InvoicingRefused
    {
        return match ($refused->reason) {
            PaymentRefused::NOT_POSITIVE => InvoicingRefused::unreadable('amount_invalid', 'amount', 'The amount must be above zero.'),
            PaymentRefused::FUTURE_DATE => InvoicingRefused::unreadable(PaymentRefused::FUTURE_DATE, 'receivedOn', 'The day must not be after today in the country of the firm.'),
            PaymentRefused::TRASHED => InvoicingRefused::conflict(PaymentRefused::TRASHED, 'The invoice is in the trash; restore it with foresi_restore_invoice first.', $refused),
            PaymentRefused::NOT_PAYABLE => InvoicingRefused::conflict(PaymentRefused::NOT_PAYABLE, 'The document is paid by its own payment or follows its invoice, such as a tax document on payment or a correction: record the payment on the invoice.', $refused),
            PaymentRefused::OVERPAID => InvoicingRefused::conflict(PaymentRefused::OVERPAID, 'The amount is more than is still to pay on the invoice. Send allow_overpayment true when the customer really paid more.', $refused),
            PaymentRefused::ALREADY_PAID => $this->alreadyPaid($refused),
            default => InvoicingRefused::conflict($refused->reason, $refused->getMessage(), $refused),
        };
    }

    /**
     * What is still to pay, when no amount was sent.
     */
    private function remaining(Invoice $invoice): Money
    {
        if (!$invoice->kind()->isPayable()) {
            throw $this->refusal(new PaymentRefused(PaymentRefused::NOT_PAYABLE));
        }
        $remaining = $this->payments->remainingOf($invoice);
        if ($remaining->minor() <= 0) {
            throw $this->alreadyPaid();
        }

        return $remaining;
    }

    private function alreadyPaid(?\Throwable $previous = null): InvoicingRefused
    {
        return InvoicingRefused::conflict(PaymentRefused::ALREADY_PAID, 'Nothing is left to pay on the invoice, so the payment was not recorded. Send allow_overpayment true with an amount when the customer really paid more.', $previous);
    }

    private function amount(string $value, Currency $currency): Money
    {
        $places = $currency->minorUnits();
        if (1 !== preg_match('/^\d{1,13}'.(0 === $places ? '' : '(\.\d{1,'.$places.'})?').'$/D', $value)) {
            throw InvoicingRefused::unreadable('amount_invalid', 'amount', \sprintf('The amount must be a decimal above zero with at most %d places, such as "1210.50".', $places));
        }

        return Money::of($value, $currency);
    }

    private function date(string $value): \DateTimeImmutable
    {
        $day = \DateTimeImmutable::createFromFormat('!Y-m-d', $value);
        if (false === $day || $day->format('Y-m-d') !== $value) {
            throw InvoicingRefused::unreadable(InvoicingRefused::DATE, 'receivedOn', 'The day must be YYYY-MM-DD.');
        }

        return $day;
    }

    /**
     * Today in the country of the firm, as the Pay dialog fills it in.
     */
    private function today(): \DateTimeImmutable
    {
        $now = \DateTimeImmutable::createFromInterface($this->clock->now());
        try {
            $now = $now->setTimezone($this->countries->for($this->instanceFirm->get()->address()->countryCode)->timezone());
        } catch (UnsupportedCountry) {
            // A country without invoicing rules keeps the zone of the server.
        }

        return new \DateTimeImmutable($now->format('Y-m-d'));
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
        try {
            return $this->store->get($this->id($id, 'invoiceId'));
        } catch (UnknownInvoice $unknown) {
            throw InvoicingRefused::notFound($unknown);
        }
    }

    private function id(string $id, string $field): string
    {
        if (1 !== preg_match(self::UUID, $id)) {
            throw InvoicingRefused::unreadable('id_invalid', $field, 'The id must be a UUID, as the read tools return it.');
        }

        return strtolower($id);
    }
}
