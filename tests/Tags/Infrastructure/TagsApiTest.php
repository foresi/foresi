<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Tests\Tags\Infrastructure;

use Foresi\Identity\Domain\ApiScope;
use Foresi\Shared\Contract\Mcp\StaffOnlyTool;
use Foresi\Shared\Contract\Operation\Operation;
use Foresi\Tags\Application\Api\CreateTagInput;
use Foresi\Tags\Application\Api\MergeTagsInput;
use Foresi\Tags\Application\Api\RestoreTagInput;
use Foresi\Tags\Application\Api\TrashTagInput;
use Foresi\Tags\Application\Api\UpdateTagInput;
use Foresi\Tags\Contract\Tags;
use Foresi\Tags\Infrastructure\Mcp\ListTagsTool;
use Foresi\Tests\Shared\Infrastructure\Api\ApiTestCase;
use Foresi\Tests\Tags\Fixtures\FixtureTagTarget;

/**
 * Tags over REST and MCP: the writes declared once with #[Operation], the
 * reads under tags:read, and both surfaces answer alike.
 */
final class TagsApiTest extends ApiTestCase
{
    private const string NOTE = '0193a000-0000-7000-8000-00000000000a';

    private string $writer;
    private ?string $session = null;

    protected function setUp(): void
    {
        parent::setUp();
        $this->writer = $this->issued([ApiScope::from('tags:write')]);
    }

    public function testATagIsCreatedRenamedMergedTrashedAndRestoredOverRest(): void
    {
        $this->send('POST', '/api/v1/tags', ['name' => ' Client ']);
        self::assertResponseStatusCodeSame(201);
        $client = $this->at('data', 'id');
        self::assertIsString($client);
        self::assertSame(['Client', 'blue', [], 0, false, null], [$this->at('data', 'name'), $this->at('data', 'colour'), $this->at('data', 'records'), $this->at('data', 'record_count'), $this->at('data', 'trashed'), $this->at('data', 'deleted_at')]);

        $this->send('POST', '/api/v1/tags', ['name' => 'CLIENT']);
        $this->assertProblem(409, 'name_taken', ['existing_id' => $client]);
        $this->send('POST', '/api/v1/tags', ['name' => 'Customer', 'colour' => 'navy']);
        $this->assertProblem(400, 'invalid_parameter', ['parameter' => 'colour']);

        $this->send('POST', '/api/v1/tags', ['name' => 'Customer', 'colour' => 'teal']);
        $customer = $this->at('data', 'id');
        self::assertIsString($customer);
        self::assertSame('teal', $this->at('data', 'colour'));
        self::getContainer()->get(Tags::class)->set(FixtureTagTarget::KIND, self::NOTE, [$customer]);

        $this->send('PATCH', '/api/v1/tags/'.$client, ['name' => 'Clients', 'colour' => 'pink']);
        self::assertResponseIsSuccessful();
        self::assertSame(['Clients', 'pink'], [$this->at('data', 'name'), $this->at('data', 'colour')]);

        $this->send('POST', '/api/v1/tags/'.$client.'/merge', ['merged_tag_ids' => [$client]]);
        $this->assertProblem(400, 'invalid_parameter', ['parameter' => 'merged_tag_ids', 'reason' => 'merge_into_itself']);
        $this->send('POST', '/api/v1/tags/'.$client.'/merge', ['merged_tag_ids' => [$customer]]);
        self::assertResponseIsSuccessful();
        self::assertSame([[['kind' => FixtureTagTarget::KIND, 'count' => 1]], 1], [$this->at('data', 'records'), $this->at('data', 'record_count')]);
        $this->get('/api/v1/tags/'.$customer, secret: $this->writer);
        $this->assertProblem(404, 'not_found');

        $this->send('POST', '/api/v1/tags/'.$client.'/trash');
        self::assertTrue($this->at('data', 'trashed'));
        self::assertIsString($this->at('data', 'deleted_at'));
        $this->get('/api/v1/tags', [], $this->writer);
        self::assertSame([], $this->json()['data']);
        $this->get('/api/v1/tags', ['trashed' => '1'], $this->writer);
        self::assertSame([$client], array_column($this->listed('data'), 'id'));
        $this->send('PATCH', '/api/v1/tags/'.$client, ['name' => 'Again']);
        $this->assertProblem(409, 'trashed');

        $this->send('POST', '/api/v1/tags/'.$client.'/restore');
        self::assertFalse($this->at('data', 'trashed'));
        $this->get('/api/v1/tags', [], $this->writer);
        self::assertSame([$client], array_column($this->listed('data'), 'id'));
    }

    public function testTheToolsWriteAndReadAsRestDoes(): void
    {
        $created = $this->tool('foresi_create_tag', ['name' => 'Urgent', 'idempotency_key' => 'create-urgent']);
        $urgent = $this->in($created, 'structuredContent', 'data', 'id');
        self::assertIsString($urgent);
        $this->tool('foresi_update_tag', ['tag_id' => $urgent, 'colour' => 'red', 'idempotency_key' => 'red-urgent']);
        $vip = $this->in($this->tool('foresi_create_tag', ['name' => 'VIP', 'idempotency_key' => 'create-vip']), 'structuredContent', 'data', 'id');
        self::assertIsString($vip);
        $this->tool('foresi_trash_tag', ['tag_id' => $vip, 'idempotency_key' => 'trash-vip']);

        foreach ([[[], [$urgent]], [['trashed' => true], [$vip]]] as [$arguments, $ids]) {
            $listed = $this->in($this->tool('foresi_list_tags', $arguments), 'structuredContent', 'data', 'items');
            $this->get('/api/v1/tags', [] === $arguments ? [] : ['trashed' => '1'], $this->writer);
            self::assertSame($this->json()['data'], $listed);
            self::assertSame($ids, array_column($this->listed('data'), 'id'));
        }
        $this->get('/api/v1/tags/'.$urgent, secret: $this->writer);
        self::assertSame('red', $this->at('data', 'colour'));

        $this->tool('foresi_restore_tag', ['tag_id' => $vip, 'idempotency_key' => 'restore-vip']);
        $merged = $this->tool('foresi_merge_tags', ['tag_id' => $urgent, 'merged_tag_ids' => [$vip], 'idempotency_key' => 'merge-vip']);
        self::assertSame($urgent, $this->in($merged, 'structuredContent', 'data', 'id'));

        $taken = $this->in($this->mcp('tools/call', ['name' => 'foresi_create_tag', 'arguments' => ['name' => 'urgent', 'idempotency_key' => 'again']]), 'result');
        self::assertIsArray($taken);
        self::assertTrue($taken['isError'] ?? false);
        self::assertStringContainsString('name_taken', json_encode($taken, \JSON_THROW_ON_ERROR));
    }

    public function testScopesDecideWhatATokenDoesAndAGuestHasNoTool(): void
    {
        $reader = $this->issued([ApiScope::from('tags:read')]);
        $this->get('/api/v1/tags', [], $reader);
        self::assertResponseIsSuccessful();
        $this->send('POST', '/api/v1/tags', ['name' => 'Board'], $reader);
        $this->assertProblem(403, 'insufficient_scope');
        $this->get('/api/v1/tags', [], $this->issued([ApiScope::from('firm:read')]));
        $this->assertProblem(403, 'insufficient_scope');
        $this->get('/api/v1/tags/0193a000-0000-7000-8000-0000000000ff', secret: $reader);
        $this->assertProblem(404, 'not_found');

        $read = self::getContainer()->get(ListTagsTool::class);
        self::assertInstanceOf(StaffOnlyTool::class, $read);
        self::assertTrue($read->staffOnly());
        foreach ([CreateTagInput::class, UpdateTagInput::class, MergeTagsInput::class, TrashTagInput::class, RestoreTagInput::class] as $input) {
            self::assertTrue(new \ReflectionClass($input)->getAttributes(Operation::class)[0]->newInstance()->staffOnly, $input);
        }
    }

    /**
     * @return list<array<mixed>>
     */
    private function listed(string|int ...$keys): array
    {
        $rows = $this->at(...$keys);
        self::assertIsArray($rows);

        return array_values(array_filter($rows, is_array(...)));
    }

    /**
     * @param array<string, mixed>|null $body
     */
    private function send(string $method, string $path, ?array $body = null, ?string $secret = null): void
    {
        $this->client->request($method, $path, server: ['HTTP_AUTHORIZATION' => 'Bearer '.($secret ?? $this->writer), 'CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json', 'HTTP_IDEMPOTENCY_KEY' => bin2hex(random_bytes(8))], content: null === $body ? null : json_encode($body, \JSON_THROW_ON_ERROR));
    }

    /**
     * @param array<string, mixed> $arguments
     *
     * @return array<mixed>
     */
    private function tool(string $name, array $arguments): array
    {
        $result = $this->in($this->mcp('tools/call', ['name' => $name, 'arguments' => [] === $arguments ? new \stdClass() : $arguments]), 'result');
        self::assertIsArray($result);
        self::assertFalse($result['isError'] ?? false, json_encode($result, \JSON_THROW_ON_ERROR));

        return $result;
    }

    /**
     * @param array<string, mixed> $params
     *
     * @return array<mixed>
     */
    private function mcp(string $method, array $params = []): array
    {
        if (null === $this->session && 'initialize' !== $method) {
            $this->mcp('initialize', ['protocolVersion' => '2025-06-18', 'capabilities' => new \stdClass(), 'clientInfo' => ['name' => 'test', 'version' => '1.0']]);
        }
        $server = ['HTTP_AUTHORIZATION' => 'Bearer '.$this->writer, 'CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json, text/event-stream', 'HTTP_MCP_PROTOCOL_VERSION' => '2025-06-18'];
        if (null !== $this->session) {
            $server['HTTP_MCP_SESSION_ID'] = $this->session;
        }
        $this->client->request('POST', '/mcp', server: $server, content: json_encode(['jsonrpc' => '2.0', 'id' => 1, 'method' => $method, 'params' => [] === $params ? new \stdClass() : $params], \JSON_THROW_ON_ERROR));
        self::assertResponseIsSuccessful();
        $this->session ??= $this->client->getResponse()->headers->get('Mcp-Session-Id');
        $body = json_decode((string) $this->client->getResponse()->getContent(), true, flags: \JSON_THROW_ON_ERROR);
        self::assertIsArray($body);

        return $body;
    }

    private function in(mixed $value, string|int ...$path): mixed
    {
        foreach ($path as $key) {
            self::assertIsArray($value);
            self::assertArrayHasKey($key, $value);
            $value = $value[$key];
        }

        return $value;
    }
}
