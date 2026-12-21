<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Tests\Invoicing\Integration\Country;

use Foresi\Identity\Domain\ApiScope;
use Foresi\Invoicing\Application\TrashInvoice;
use Foresi\Invoicing\Domain\Invoice;
use Foresi\Shared\Infrastructure\Api\Cursor;
use Foresi\Tests\Invoicing\Support\IssuesInvoices;
use Foresi\Tests\Shared\Infrastructure\Api\ApiTestCase;

/**
 * GET /api/v1/invoices and /api/v1/invoices/{id}: the documents of the token's
 * organisation, narrowed by the query string and read by cursor.
 */
final class InvoiceApiTest extends ApiTestCase
{
    use IssuesInvoices;

    public function testAnItemOfTheListIsWrittenAsTheDocumentHoldsIt(): void
    {
        $invoice = $this->flushed(fn (): Invoice => $this->invoice('2026-11-02', '2099-12-31'));

        $this->get('/api/v1/invoices');

        self::assertResponseIsSuccessful();
        self::assertResponseHeaderSame('Content-Type', 'application/json');
        self::assertSame([], $this->client->getResponse()->headers->getCookies());
        self::assertSame([
            'data' => [[
                'id' => $invoice->id(),
                'number' => $invoice->number(),
                'kind' => 'invoice',
                'firm' => ['id' => $this->firmId, 'name' => 'Example Firm s.r.o.'],
                'customer' => ['id' => $this->customerId, 'name' => 'Example Customer a.s.'],
                'issue_date' => '2026-11-02',
                'due_date' => '2099-12-31',
                'tax_point_date' => '2026-11-02',
                'total' => ['amount_minor' => 242000, 'currency' => 'CZK', 'minor_units' => 2],
                'paid' => ['amount_minor' => 0, 'currency' => 'CZK', 'minor_units' => 2],
                'remaining' => ['amount_minor' => 242000, 'currency' => 'CZK', 'minor_units' => 2],
                'payment_state' => 'unpaid',
                'overdue' => false,
                'sent' => false,
                'sent_at' => null,
                'delivered' => false,
                'trashed' => false,
                'created_at' => $invoice->createdAt()->format(\DATE_ATOM),
            ]],
            'next_cursor' => null,
            'applied_view' => null,
        ], $this->json());
    }

    public function testTheDetailHoldsTheLinesThePaymentsAndTheBalances(): void
    {
        $invoice = $this->flushed(fn (): Invoice => $this->invoice('2026-11-02', '2026-11-30'));
        $payment = $this->flushed(fn (): \Foresi\Invoicing\Domain\Payment => $this->payment('2026-11-12', [$invoice->id() => '1000']));

        $this->get('/api/v1/invoices/'.$invoice->id());

        self::assertResponseIsSuccessful();
        $lineId = $this->at('data', 'lines', 0, 'id');
        self::assertIsString($lineId);
        self::assertTrue(\Symfony\Component\Uid\Uuid::isValid($lineId));
        self::assertSame(['data' => [
            'id' => $invoice->id(),
            'number' => $invoice->number(),
            'kind' => 'invoice',
            'firm' => ['id' => $this->firmId, 'name' => 'Example Firm s.r.o.'],
            'customer' => [
                'id' => $this->customerId,
                'name' => 'Example Customer a.s.',
                'registration_number' => '87654320',
                'vat_id' => 'CZ87654320',
                'address' => ['street' => 'Customer Street 2', 'city' => 'Customer City', 'postal_code' => '200 00', 'country_code' => 'CZ'],
            ],
            'issue_date' => '2026-11-02',
            'due_date' => '2026-11-30',
            'tax_point_date' => '2026-11-02',
            'currency' => 'CZK',
            'exchange_rate' => '1',
            'exchange_rate_date' => null,
            'variable_symbol' => '20260001',
            'order_number' => 'PO-1',
            'description' => 'Consulting',
            'payment_method' => 'bank_transfer',
            'net' => ['amount_minor' => 200000, 'currency' => 'CZK', 'minor_units' => 2],
            'vat' => ['amount_minor' => 42000, 'currency' => 'CZK', 'minor_units' => 2],
            'total' => ['amount_minor' => 242000, 'currency' => 'CZK', 'minor_units' => 2],
            'home' => [
                'net' => ['amount_minor' => 200000, 'currency' => 'CZK', 'minor_units' => 2],
                'vat' => ['amount_minor' => 42000, 'currency' => 'CZK', 'minor_units' => 2],
                'total' => ['amount_minor' => 242000, 'currency' => 'CZK', 'minor_units' => 2],
                'vat_rates' => [],
            ],
            'payment_state' => 'partly_paid',
            'paid_note' => false,
            'sent' => false,
            'sent_at' => null,
            'delivered' => false,
            'trashed' => false,
            'created_at' => $invoice->createdAt()->format(\DATE_ATOM),
            'corrected_invoice_id' => null,
            'lines' => [[
                'id' => $lineId,
                'source_line_id' => null,
                'description' => 'Work',
                'quantity' => '2.0000',
                'unit' => 'h',
                'unit_price' => ['amount_minor' => 100000, 'currency' => 'CZK', 'minor_units' => 2],
                'price_type' => 'without_vat',
                'discount_percent' => '0.00',
                'vat_treatment' => 'standard',
                'vat_rate_kind' => 'base',
                'vat_rate_percent' => '21.00',
                'net' => ['amount_minor' => 200000, 'currency' => 'CZK', 'minor_units' => 2],
                'vat' => ['amount_minor' => 42000, 'currency' => 'CZK', 'minor_units' => 2],
                'gross' => ['amount_minor' => 242000, 'currency' => 'CZK', 'minor_units' => 2],
            ]],
            'payments' => [[
                'payment_id' => $payment->id(),
                'received_on' => '2026-11-12',
                'allocated' => ['amount_minor' => 100000, 'currency' => 'CZK', 'minor_units' => 2],
                'settlement' => ['amount_minor' => 0, 'currency' => 'CZK', 'minor_units' => 2],
                'method' => 'bank_transfer',
                'source' => 'manual',
            ]],
            'corrections' => [],
            'balances' => [
                'paid' => ['amount_minor' => 100000, 'currency' => 'CZK', 'minor_units' => 2],
                'corrections' => ['amount_minor' => 0, 'currency' => 'CZK', 'minor_units' => 2],
                'remaining' => ['amount_minor' => 142000, 'currency' => 'CZK', 'minor_units' => 2],
                'to_refund' => ['amount_minor' => 0, 'currency' => 'CZK', 'minor_units' => 2],
            ],
        ]], $this->json());
    }

    public function testTheKindNarrowsTheList(): void
    {
        $invoice = $this->flushed(fn (): Invoice => $this->invoice());

        $this->get('/api/v1/invoices', ['kind' => 'invoice']);
        self::assertSame([$invoice->id()], $this->ids());

        $this->get('/api/v1/invoices', ['kind' => 'advance']);
        self::assertSame([], $this->ids());
    }

    public function testTheCustomerNarrowsTheList(): void
    {
        [$first, $other, $otherCustomer] = $this->flushed(function (): array {
            $first = $this->invoice();
            $customer = $this->otherCustomer();

            return [$first, $this->invoice(customerId: $customer), $customer];
        });

        $this->get('/api/v1/invoices', ['customer_id' => $otherCustomer]);
        self::assertSame([$other->id()], $this->ids());
        $this->get('/api/v1/invoices', ['customer_id' => strtoupper($this->customerId)]);
        self::assertSame([$first->id()], $this->ids(), 'An id is read whatever its case.');
    }

    public function testTheStateNarrowsTheList(): void
    {
        [$paid, $overdue, $unpaid] = $this->flushed(function (): array {
            $paid = $this->invoice('2026-11-01', '2099-12-31');
            $this->payment('2026-11-05', [$paid->id() => '2420']);

            return [$paid, $this->invoice('2020-01-01', '2020-01-15'), $this->invoice('2026-11-01', '2099-12-31')];
        });

        $this->get('/api/v1/invoices', ['state' => 'paid']);
        self::assertSame([$paid->id()], $this->ids());
        self::assertSame('paid', $this->at('data', 0, 'payment_state'));
        $this->get('/api/v1/invoices', ['state' => 'overdue']);
        self::assertSame([$overdue->id()], $this->ids());
        self::assertTrue($this->at('data', 0, 'overdue'));
        $this->get('/api/v1/invoices', ['state' => 'unpaid']);
        self::assertSame([$unpaid->id(), $overdue->id()], $this->ids());
    }

    public function testTheTrashIsListedOnlyWhenAskedFor(): void
    {
        [$kept, $trashed] = $this->flushed(function (): array {
            $kept = $this->invoice();
            $trashed = $this->invoice();
            self::getContainer()->get(TrashInvoice::class)->trash($trashed->id(), 'Wrong customer');

            return [$kept, $trashed];
        });

        $this->get('/api/v1/invoices');
        self::assertSame([$kept->id()], $this->ids());
        $this->get('/api/v1/invoices', ['trashed' => 'false']);
        self::assertSame([$kept->id()], $this->ids());
        $this->get('/api/v1/invoices', ['trashed' => 'true']);
        self::assertSame([$trashed->id()], $this->ids());
        self::assertTrue($this->at('data', 0, 'trashed'));
    }

    public function testTheIssueDaysAreInclusive(): void
    {
        [$early, $middle, $late] = $this->flushed(fn (): array => [
            $this->invoice('2026-11-01', '2026-11-30'),
            $this->invoice('2026-11-05', '2026-11-30'),
            $this->invoice('2026-11-10', '2026-11-30'),
        ]);

        $this->get('/api/v1/invoices', ['issued_from' => '2026-11-05']);
        self::assertSame([$late->id(), $middle->id()], $this->ids());
        $this->get('/api/v1/invoices', ['issued_to' => '2026-11-05']);
        self::assertSame([$middle->id(), $early->id()], $this->ids());
        $this->get('/api/v1/invoices', ['issued_from' => '2026-11-05', 'issued_to' => '2026-11-05']);
        self::assertSame([$middle->id()], $this->ids());
    }

    public function testTheTextIsLookedForInTheNumber(): void
    {
        [$first, $second] = $this->flushed(fn (): array => [$this->invoice(), $this->invoice()]);

        $this->get('/api/v1/invoices', ['q' => ' '.$second->number().' ']);
        self::assertSame([$second->id()], $this->ids());
        $this->get('/api/v1/invoices', ['q' => 'Nothing like it']);
        self::assertSame([], $this->ids());
        self::assertNotSame($first->id(), $second->id());
    }

    public function testTheCursorPagesThroughTheListWithoutOverlap(): void
    {
        $ids = $this->flushed(fn (): array => array_map(fn (int $day): string => $this->invoice(\sprintf('2026-11-%02d', $day), '2026-11-30')->id(), [1, 2, 3, 4, 5]));

        self::assertSame([[$ids[4], $ids[3]], [$ids[2], $ids[1]], [$ids[0]]], $this->pages('/api/v1/invoices', 2));
        $this->get('/api/v1/invoices', ['limit' => '2']);
        self::assertSame(Cursor::encode($ids[3]), $this->json()['next_cursor']);
        self::assertSame([[$ids[4], $ids[3], $ids[2], $ids[1], $ids[0]]], $this->pages('/api/v1/invoices', 5), 'A slice that ends with the last row has no cursor.');
    }

    public function testATokenScopedToAnotherResourceReadsNothing(): void
    {
        $invoice = $this->flushed(fn (): Invoice => $this->invoice());
        $secret = $this->issued([ApiScope::from('contacts:write')]);

        $this->get('/api/v1/invoices', secret: $secret);
        $this->assertProblem(403, 'insufficient_scope');

        $this->get('/api/v1/invoices/'.$invoice->id(), secret: $secret);
        $this->assertProblem(403, 'insufficient_scope');
    }
}
