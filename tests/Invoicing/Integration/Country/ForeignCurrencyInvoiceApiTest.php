<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Tests\Invoicing\Integration\Country;

use Foresi\ExchangeRate\Contract\RateSource;
use Foresi\Identity\Domain\ApiScope;
use Foresi\Tests\ExchangeRate\Support\FakeRateSource;
use Foresi\Tests\Shared\Infrastructure\Api\ApiTestCase;

/**
 * Sales documents in a currency other than the firm's, written over REST and
 * MCP: the rate of the tax point, or a typed one, fixed on the document with its
 * VAT in the currency of the firm; corrections in the rate of what they correct.
 */
final class ForeignCurrencyInvoiceApiTest extends ApiTestCase
{
    private string $writer;
    private FakeRateSource $rates;

    protected function setUp(): void
    {
        parent::setUp();
        $this->rates = new FakeRateSource();
        self::getContainer()->set(RateSource::class, $this->rates);
        $this->writer = $this->issued([ApiScope::from('invoices:write')]);
    }

    public function testAnInvoiceInEuroTakesTheRateOfItsTaxPointAndStatesItsVatInCrowns(): void
    {
        $this->send('POST', '/api/v1/invoices', $this->fields());

        self::assertResponseStatusCodeSame(201);
        self::assertSame('EUR', $this->at('data', 'currency'));
        self::assertSame(['amount_minor' => 12_100, 'currency' => 'EUR', 'minor_units' => 2], $this->at('data', 'total'));
        self::assertSame('24.3', $this->at('data', 'exchange_rate'), 'Sunday has the rate published on Friday.');
        self::assertSame('2026-11-06', $this->at('data', 'exchange_rate_date'));
        self::assertSame(['amount_minor' => 243_000, 'currency' => 'CZK', 'minor_units' => 2], $this->at('data', 'home', 'net'));
        self::assertSame(['amount_minor' => 51_030, 'currency' => 'CZK', 'minor_units' => 2], $this->at('data', 'home', 'vat'));
        self::assertSame(['amount_minor' => 294_030, 'currency' => 'CZK', 'minor_units' => 2], $this->at('data', 'home', 'total'));
        $rates = $this->at('data', 'home', 'vat_rates');
        self::assertIsArray($rates);
        self::assertCount(1, $rates);
    }

    public function testATypedRateIsKeptAsTyped(): void
    {
        $this->send('POST', '/api/v1/invoices', ['exchange_rate' => '25,10'] + $this->fields());

        self::assertResponseStatusCodeSame(201);
        self::assertSame('25.1', $this->at('data', 'exchange_rate'));
        self::assertNull($this->at('data', 'exchange_rate_date'), 'A typed rate was published on no day.');
        self::assertSame(['amount_minor' => 52_710, 'currency' => 'CZK', 'minor_units' => 2], $this->at('data', 'home', 'vat'), '21.00 EUR at 25.1.');
        self::assertSame([], $this->rates->asked, 'No rate was looked up.');
    }

    public function testAnInvoiceInTheCurrencyOfTheFirmHasTheRateOne(): void
    {
        $this->send('POST', '/api/v1/invoices', ['currency' => 'CZK'] + $this->fields());

        self::assertResponseStatusCodeSame(201);
        self::assertSame('1', $this->at('data', 'exchange_rate'));
        self::assertNull($this->at('data', 'exchange_rate_date'));
        self::assertSame($this->at('data', 'total'), $this->at('data', 'home', 'total'));
        self::assertSame([], $this->at('data', 'home', 'vat_rates'));
    }

    public function testTheRefusalsNameTheirField(): void
    {
        $this->send('POST', '/api/v1/invoices', ['tax_point_date' => '2026-10-01', 'issue_date' => '2026-10-01'] + $this->fields());
        $this->assertProblem(400, 'invalid_parameter', ['parameter' => 'exchange_rate', 'reason' => 'exchange_rate_unavailable']);

        $this->send('POST', '/api/v1/invoices', ['exchange_rate' => '-1'] + $this->fields());
        $this->assertProblem(400, 'invalid_parameter', ['parameter' => 'exchange_rate', 'reason' => 'exchange_rate_invalid']);

        $this->send('POST', '/api/v1/invoices', ['kind' => 'advance'] + $this->fields());
        $this->assertProblem(400, 'invalid_parameter', ['parameter' => 'currency', 'reason' => 'currency_advance']);

        $this->send('POST', '/api/v1/invoices', ['kind' => 'advance', 'exchange_rate' => '-1'] + $this->fields());
        $this->assertProblem(400, 'invalid_parameter', ['parameter' => 'currency', 'reason' => 'currency_advance', 'problems' => ['currency: currency_advance', 'exchange_rate: exchange_rate_invalid']]);

        $this->get('/api/v1/invoices', secret: $this->writer);
        self::assertSame([], $this->ids());
    }

    public function testAnUpdateKeepsTheRateWhileTheTaxPointStays(): void
    {
        $id = $this->created();
        $this->rates->publish('2026-11-06', '30.000', '15.000');

        $this->send('PATCH', '/api/v1/invoices/'.$id, ['order_number' => 'PO-1']);
        self::assertResponseIsSuccessful();
        self::assertSame('24.3', $this->at('data', 'exchange_rate'), 'The rate fixed at issue stays.');

        $this->send('PATCH', '/api/v1/invoices/'.$id, ['tax_point_date' => '2026-11-10', 'issue_date' => '2026-11-10']);
        self::assertResponseIsSuccessful();
        self::assertSame('24.335', $this->at('data', 'exchange_rate'), 'A new tax point has the rate of its day.');
        self::assertSame('2026-11-10', $this->at('data', 'exchange_rate_date'));

        $this->send('PATCH', '/api/v1/invoices/'.$id, ['currency' => 'USD']);
        $this->assertProblem(400, 'invalid_parameter', ['parameter' => 'currency', 'reason' => 'invalid_input']);
    }

    public function testMcpIssuesInTheCurrencyAgreed(): void
    {
        $result = $this->tool('foresi_create_invoice', $this->fields());

        self::assertFalse($result['isError'] ?? false, json_encode($result, \JSON_THROW_ON_ERROR));
        $content = $result['structuredContent'] ?? null;
        self::assertIsArray($content);
        $data = $content['data'] ?? null;
        self::assertIsArray($data);
        self::assertSame('EUR', $data['currency']);
        self::assertSame('24.3', $data['exchange_rate']);
    }

    /**
     * @return array<string, mixed>
     */
    private function fields(): array
    {
        return [
            'customer_id' => $this->customerId,
            'currency' => 'EUR',
            'issue_date' => '2026-11-08',
            'lines' => [['text' => 'Consulting', 'unit_price' => '100.00', 'quantity' => '1', 'unit' => 'h']],
        ];
    }

    private function created(): string
    {
        $this->send('POST', '/api/v1/invoices', $this->fields());
        self::assertResponseStatusCodeSame(201);
        $id = $this->at('data', 'id');
        self::assertIsString($id);

        return $id;
    }

    /**
     * @param array<string, mixed>|null $body
     */
    private function send(string $method, string $path, ?array $body = null): void
    {
        $this->client->request($method, $path, server: [
            'HTTP_AUTHORIZATION' => 'Bearer '.$this->writer,
            'CONTENT_TYPE' => 'application/json',
            'HTTP_ACCEPT' => 'application/json',
        ], content: null === $body ? null : json_encode((object) $body, \JSON_THROW_ON_ERROR));
    }

    /**
     * @param array<string, mixed> $arguments
     *
     * @return array<mixed>
     */
    private function tool(string $name, array $arguments): array
    {
        $server = [
            'HTTP_AUTHORIZATION' => 'Bearer '.$this->writer,
            'CONTENT_TYPE' => 'application/json',
            'HTTP_ACCEPT' => 'application/json, text/event-stream',
            'HTTP_MCP_PROTOCOL_VERSION' => '2025-06-18',
        ];
        $this->client->request('POST', '/mcp', server: $server, content: json_encode(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'initialize', 'params' => ['protocolVersion' => '2025-06-18', 'capabilities' => new \stdClass(), 'clientInfo' => ['name' => 'test', 'version' => '1.0']]], \JSON_THROW_ON_ERROR));
        $session = $this->client->getResponse()->headers->get('Mcp-Session-Id');
        if (null !== $session) {
            $server['HTTP_MCP_SESSION_ID'] = $session;
        }
        $this->client->request('POST', '/mcp', server: $server, content: json_encode(['jsonrpc' => '2.0', 'id' => 2, 'method' => 'tools/call', 'params' => ['name' => $name, 'arguments' => $arguments]], \JSON_THROW_ON_ERROR));
        $body = json_decode((string) $this->client->getResponse()->getContent(), true, 512, \JSON_THROW_ON_ERROR);
        self::assertIsArray($body);
        $result = $body['result'] ?? null;
        self::assertIsArray($result);

        return $result;
    }
}
