<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Tests\Country\Infrastructure;

use Foresi\Identity\Domain\ApiScope;
use Foresi\Tests\Shared\Infrastructure\Api\ApiTestCase;

/**
 * The Peppol address of a contact over REST and MCP: two custom fields of it. The
 * codes of the schemes are digits, which PHP keeps as ints where they are array keys,
 * so they must come out as texts, the leading zero kept.
 */
final class PeppolContactFieldsApiTest extends ApiTestCase
{
    private string $writer;
    private string $contactId;
    private ?string $session = null;

    protected function setUp(): void
    {
        parent::setUp();
        $this->writer = $this->issued([ApiScope::from('contacts:write')]);
        $this->send('POST', '/api/v1/contacts', ['kind' => 'person', 'display_name' => 'Petra Example', 'street' => 'Example Street 1', 'city' => 'Example City', 'postal_code' => '100 00', 'country_code' => 'CZ', 'custom_fields' => ['country_peppol_scheme' => '9929', 'country_peppol_id' => 'CZ87654320']]);
        self::assertResponseStatusCodeSame(201);
        $id = $this->at('data', 'id');
        self::assertIsString($id);
        $this->contactId = $id;
    }

    public function testTheFieldsAreListedWithTheSchemesAsTexts(): void
    {
        $this->get('/api/v1/fields', ['record' => 'contact'], $this->writer);

        self::assertResponseIsSuccessful();
        $fields = array_column((array) $this->at('data'), null, 'key');
        $scheme = $fields['country_peppol_scheme'] ?? null;
        $id = $fields['country_peppol_id'] ?? null;
        self::assertIsArray($scheme);
        self::assertIsArray($id);
        self::assertSame(['select', 'country', false], [$scheme['kind'], $scheme['module'], $scheme['guests']]);
        self::assertSame(['text', 'country', false], [$id['kind'], $id['module'], $id['guests']]);
        self::assertIsArray($scheme['options']);
        $keys = array_column($scheme['options'], 'key');
        self::assertCount(83, $keys);
        self::assertContains('0088', $keys);
        self::assertContains('9929', $keys);
        $label = array_column($scheme['options'], 'label', 'key')['9929'] ?? null;
        self::assertIsString($label);
        self::assertStringEndsWith('(9929)', $label);
    }

    public function testTheAddressIsWrittenAndReadOverRestAndMcp(): void
    {
        self::assertSame(['9929', 'CZ87654320'], $this->address());

        $call = $this->tool('foresi_update_contact', ['contact_id' => $this->contactId, 'custom_fields' => ['country_peppol_scheme' => '0088', 'country_peppol_id' => '1548079098355']]);
        self::assertFalse($call['isError'] ?? false, json_encode($call, \JSON_THROW_ON_ERROR));
        self::assertSame(['0088', '1548079098355'], $this->address());

        $this->send('PATCH', '/api/v1/contacts/'.$this->contactId, ['custom_fields' => ['country_peppol_scheme' => null, 'country_peppol_id' => null]]);
        self::assertSame([null, null], $this->address());
    }

    public function testASchemeTheListHasNotIsRefused(): void
    {
        $this->send('PATCH', '/api/v1/contacts/'.$this->contactId, ['custom_fields' => ['country_peppol_scheme' => '0037']]);
        $this->assertProblem(400, 'invalid_parameter', ['parameter' => 'custom_fields.country_peppol_scheme', 'reason' => 'invalid_value']);

        $this->send('PATCH', '/api/v1/contacts/'.$this->contactId, ['custom_fields' => ['country_peppol_id' => str_repeat('1', 131)]]);
        $this->assertProblem(400, 'invalid_parameter', ['parameter' => 'custom_fields.country_peppol_id', 'reason' => 'invalid_value']);
    }

    /**
     * @return array{mixed, mixed}
     */
    private function address(): array
    {
        $this->get('/api/v1/contacts/'.$this->contactId, secret: $this->writer);

        return [$this->at('data', 'custom_fields', 'country_peppol_scheme'), $this->at('data', 'custom_fields', 'country_peppol_id')];
    }

    /**
     * @param array<string, mixed> $body
     */
    private function send(string $method, string $path, array $body): void
    {
        $this->client->request($method, $path, server: ['HTTP_AUTHORIZATION' => 'Bearer '.$this->writer, 'CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json'], content: json_encode($body, \JSON_THROW_ON_ERROR));
    }

    /**
     * @param array<string, mixed> $arguments
     *
     * @return array<mixed>
     */
    private function tool(string $name, array $arguments): array
    {
        $result = $this->mcp('tools/call', ['name' => $name, 'arguments' => $arguments])['result'] ?? null;
        self::assertIsArray($result);

        return $result;
    }

    /**
     * @param array<string, mixed> $params
     *
     * @return array<mixed>
     */
    private function mcp(string $method, array $params): array
    {
        if (null === $this->session && 'initialize' !== $method) {
            $this->mcp('initialize', ['protocolVersion' => '2025-06-18', 'capabilities' => new \stdClass(), 'clientInfo' => ['name' => 'test', 'version' => '1.0']]);
        }
        $server = ['HTTP_AUTHORIZATION' => 'Bearer '.$this->writer, 'CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json, text/event-stream', 'HTTP_MCP_PROTOCOL_VERSION' => '2025-06-18'];
        if (null !== $this->session) {
            $server['HTTP_MCP_SESSION_ID'] = $this->session;
        }
        $this->client->request('POST', '/mcp', server: $server, content: json_encode(['jsonrpc' => '2.0', 'id' => 1, 'method' => $method, 'params' => $params], \JSON_THROW_ON_ERROR));
        self::assertResponseIsSuccessful();
        $this->session ??= $this->client->getResponse()->headers->get('Mcp-Session-Id');
        $body = json_decode((string) $this->client->getResponse()->getContent(), true, flags: \JSON_THROW_ON_ERROR);
        self::assertIsArray($body);

        return $body;
    }
}
