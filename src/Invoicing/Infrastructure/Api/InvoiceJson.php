<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Invoicing\Infrastructure\Api;

use Foresi\Invoicing\Application\InvoicePaymentLine;
use Foresi\Invoicing\Application\PaymentState;
use Foresi\Invoicing\Application\Query\InvoiceDetail;
use Foresi\Invoicing\Application\Query\InvoiceListItem;
use Foresi\Invoicing\Contract\RateSummary;
use Foresi\Invoicing\Domain\Invoice;
use Foresi\Invoicing\Domain\InvoiceLine;
use Foresi\Party\Domain\Address;
use Foresi\Party\Domain\LegalEntity;
use Foresi\Shared\Domain\Money;
use Foresi\Shared\Infrastructure\Api\JsonValues;

/**
 * Sales documents as the REST API and the MCP tools write them. The names are the
 * ones the document holds. The history stays on the screen. "sent" and "sent_at" say
 * whether and when it went to the customer; "delivered" is their older, deprecated name.
 */
final class InvoiceJson
{
    /**
     * @return array<string, mixed>
     */
    public static function item(InvoiceListItem $item, LegalEntity $firm): array
    {
        $row = $item->row;

        return [
            'id' => $row->id,
            'number' => $row->number,
            'kind' => $row->kind->value,
            'firm' => ['id' => $firm->id(), 'name' => $row->firmName],
            'customer' => ['id' => $item->customerId, 'name' => $row->customerName],
            'issue_date' => JsonValues::date($row->issueDate),
            'due_date' => JsonValues::date($row->dueDate),
            'tax_point_date' => JsonValues::date($item->taxPointDate),
            'total' => JsonValues::money($row->payable),
            'paid' => JsonValues::money($row->paid),
            'remaining' => JsonValues::money($row->remaining()),
            'payment_state' => $row->payment->value,
            'overdue' => $row->overdue,
            'sent' => $row->delivered,
            'sent_at' => JsonValues::timestamp($item->sentAt),
            // Deprecated: the same as "sent", kept for the clients that read it.
            'delivered' => $row->delivered,
            'trashed' => $row->trashed,
            'created_at' => JsonValues::timestamp($item->createdAt),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public static function detail(InvoiceDetail $detail, LegalEntity $firm): array
    {
        $invoice = $detail->invoice;
        $customer = $invoice->customer();

        return [
            'id' => $invoice->id(),
            'number' => $invoice->number(),
            'kind' => $invoice->kind()->value,
            'firm' => ['id' => $firm->id(), 'name' => $invoice->issuer()->name],
            'customer' => [
                'id' => $invoice->customerParty()->id(),
                'name' => $customer->name,
                'registration_number' => $customer->registrationNumber,
                'vat_id' => $customer->vatId,
                'address' => self::address($customer->address),
            ],
            'issue_date' => JsonValues::date($invoice->issueDate()),
            'due_date' => JsonValues::date($invoice->dueDate()),
            'tax_point_date' => JsonValues::date($invoice->taxPointDate()),
            'currency' => $invoice->currency()->code(),
            'exchange_rate' => $invoice->exchangeRate(),
            'exchange_rate_date' => JsonValues::date($invoice->exchangeRateDate()),
            'variable_symbol' => $invoice->variableSymbol(),
            'order_number' => $invoice->orderNumber(),
            'description' => $invoice->description(),
            'payment_method' => $invoice->paymentMethod()->value,
            'net' => JsonValues::money($invoice->net()),
            'vat' => JsonValues::money($invoice->vat()),
            'total' => JsonValues::money($invoice->payable()),
            'home' => self::home($invoice),
            'payment_state' => PaymentState::ofDocument($invoice->kind(), $invoice->payable(), $detail->paid, $detail->corrections)->value,
            'paid_note' => $invoice->paidNote(),
            'sent' => $invoice->isDelivered(),
            'sent_at' => JsonValues::timestamp($invoice->deliveredAt()),
            // Deprecated: the same as "sent", kept for the clients that read it.
            'delivered' => $invoice->isDelivered(),
            'trashed' => $invoice->isTrashed(),
            'created_at' => JsonValues::timestamp($invoice->createdAt()),
            'corrected_invoice_id' => $invoice->correctedInvoiceId(),
            'lines' => array_map(self::line(...), $detail->lines),
            'payments' => array_map(self::payment(...), $detail->payments),
            'corrections' => array_map(self::correction(...), $detail->corrective),
            'balances' => [
                'paid' => JsonValues::money($detail->paid),
                'corrections' => JsonValues::money($detail->corrections),
                'remaining' => JsonValues::money($detail->remaining),
                'to_refund' => JsonValues::money($detail->toRefund),
            ],
        ];
    }

    /**
     * The amounts in the currency of the firm, as the document fixed them: the same
     * as net, vat and total for a document in it. A document in another currency
     * gives them per VAT rate as well, without the rounding of the total.
     *
     * @return array<string, mixed>
     */
    private static function home(Invoice $invoice): array
    {
        $summaries = $invoice->homeSummaries();
        if (null === $summaries) {
            return ['net' => JsonValues::money($invoice->net()), 'vat' => JsonValues::money($invoice->vat()), 'total' => JsonValues::money($invoice->payable()), 'vat_rates' => []];
        }
        $zero = Money::ofMinor(0, $invoice->homeCurrency());
        [$net, $vat, $gross] = [$zero, $zero, $zero];
        foreach ($summaries as $summary) {
            [$net, $vat, $gross] = [$net->plus($summary->base), $vat->plus($summary->vat), $gross->plus($summary->gross)];
        }

        return [
            'net' => JsonValues::money($net),
            'vat' => JsonValues::money($vat),
            'total' => JsonValues::money($gross),
            'vat_rates' => array_map(static fn (RateSummary $summary): array => [
                'vat_treatment' => $summary->treatment->value,
                'vat_rate_percent' => $summary->rate?->decimal(),
                'base' => JsonValues::money($summary->base),
                'vat' => JsonValues::money($summary->vat),
            ], $summaries),
        ];
    }

    /**
     * A line, in the order of the document.
     *
     * @return array<string, mixed>
     */
    private static function line(InvoiceLine $line): array
    {
        return [
            'id' => $line->id(),
            'source_line_id' => $line->sourceLineId(),
            'description' => $line->text(),
            'quantity' => $line->quantity()->toDecimal(),
            'unit' => $line->unit(),
            'unit_price' => JsonValues::money($line->price()),
            'price_type' => $line->priceType()->value,
            'discount_percent' => $line->discount()->decimal(),
            'vat_treatment' => $line->treatment()->value,
            'vat_rate_kind' => $line->rateKind()?->value,
            'vat_rate_percent' => $line->rate()?->decimal(),
            'net' => JsonValues::money($line->net()),
            'vat' => JsonValues::money($line->vat()),
            'gross' => JsonValues::money($line->gross()),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private static function payment(InvoicePaymentLine $payment): array
    {
        return [
            'payment_id' => $payment->paymentId,
            'received_on' => JsonValues::date($payment->receivedOn),
            'allocated' => JsonValues::money($payment->allocated),
            'settlement' => JsonValues::money($payment->settlement),
            'method' => $payment->method->value,
            'source' => $payment->source->value,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private static function correction(Invoice $correction): array
    {
        return [
            'id' => $correction->id(),
            'number' => $correction->number(),
            'issue_date' => JsonValues::date($correction->issueDate()),
            'total' => JsonValues::money($correction->payable()),
        ];
    }

    /**
     * @return array{street: string, city: string, postal_code: string, country_code: string}
     */
    private static function address(Address $address): array
    {
        return ['street' => $address->street, 'city' => $address->city, 'postal_code' => $address->postalCode, 'country_code' => $address->countryCode];
    }
}
