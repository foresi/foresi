<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Tests\Shared\Infrastructure\Operation;

use Foresi\Shared\Infrastructure\Language\InstalledLanguages;
use Foresi\Shared\Infrastructure\Mcp\ReadToolLoader;
use Foresi\Shared\Infrastructure\Operation\IdempotencyKeyRequired;
use Foresi\Shared\Infrastructure\Operation\OperationController;
use Foresi\Shared\Infrastructure\Operation\OperationDefinition;
use Foresi\Shared\Infrastructure\Operation\OperationDocs;
use Foresi\Shared\Infrastructure\Operation\OperationRunner;
use Foresi\Shared\Infrastructure\Operation\Operations;
use Foresi\Shared\Infrastructure\Operation\OperationTool;
use Foresi\Tests\Shared\Infrastructure\Mcp\FakeReadTool;
use Foresi\Tests\Shared\Infrastructure\Mcp\FakeScopes;
use Foresi\Tests\Shared\Infrastructure\Mcp\ToolCalls;
use Mcp\Capability\Registry;
use OpenApi\Annotations\OpenApi;
use OpenApi\Annotations\Operation as OpenApiOperation;
use OpenApi\Annotations\Parameter;
use OpenApi\Context;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;

/**
 * An operation declared with requiresIdempotencyKey (module API 3.15) is
 * refused without a key on both surfaces, after the scope and before anything
 * runs or the write budget is spent; its schema and its OpenAPI entry say the
 * key is required. Other operations keep the key optional.
 */
final class KeyedOperationTest extends TestCase
{
    private KeyedThingHandler $handler;

    protected function setUp(): void
    {
        $this->handler = new KeyedThingHandler();
    }

    public function testTheRunnerRefusesACallWithoutAKeyAfterTheScope(): void
    {
        $definition = OperationDefinition::of($this->handler);
        $scopes = new FakeScopes();
        $scopes->refuse = true;
        try {
            new OperationRunner($scopes)->run($definition, ['thing_id' => 't', 'amount' => '1'], false);
            self::fail('It ran.');
        } catch (\DomainException $refused) {
            self::assertNotInstanceOf(IdempotencyKeyRequired::class, $refused, 'The scope is checked first.');
        }

        try {
            new OperationRunner(new FakeScopes())->run($definition, ['thing_id' => 't', 'amount' => '1'], false);
            self::fail('It ran.');
        } catch (IdempotencyKeyRequired $required) {
            self::assertSame(IdempotencyKeyRequired::MESSAGE, $required->getMessage());
        }
        self::assertSame(0, $this->handler->runs);

        self::assertSame(['paid' => true], new OperationRunner(new FakeScopes())->run($definition, ['thing_id' => 't', 'amount' => '1'], true)->data);
        self::assertSame(['paid' => true], new OperationRunner(new FakeScopes())->run($definition, ['thing_id' => 't', 'amount' => '1'])->data);
        self::assertSame(2, $this->handler->runs);
        self::assertSame(['ok' => true], new OperationRunner(new FakeScopes())->run(OperationDefinition::of(new ThingHandler()), ['thing_id' => 't', 'name' => 'Lamp'], false)->data, 'Another operation needs no key.');
    }

    public function testRestRefusesARequestWithoutTheHeaderAndNamesIt(): void
    {
        $controller = new OperationController($this->operations(), new OperationRunner(new FakeScopes()));

        $refused = $controller($this->request([]));

        self::assertSame(400, $refused->getStatusCode());
        self::assertSame('application/problem+json', $refused->headers->get('Content-Type'));
        $problem = json_decode((string) $refused->getContent(), true);
        self::assertIsArray($problem);
        self::assertSame(['detail' => IdempotencyKeyRequired::MESSAGE, 'code' => 'idempotency_key_required', 'parameter' => 'Idempotency-Key'], array_intersect_key($problem, ['code' => 1, 'detail' => 1, 'parameter' => 1]));
        self::assertSame(0, $this->handler->runs);

        $done = $controller($this->request(['HTTP_IDEMPOTENCY_KEY' => 'pay-1']));

        self::assertSame(201, $done->getStatusCode());
        self::assertSame(1, $this->handler->runs);
    }

    public function testMcpRefusesACallWithoutAKeyBeforeTheWriteBudget(): void
    {
        $call = ToolCalls::create(writes: 1);
        $tool = new OperationTool(OperationDefinition::of($this->handler), new OperationRunner(new FakeScopes()));
        self::assertTrue($tool->requiresIdempotencyKey());
        self::assertFalse(new OperationTool(OperationDefinition::of(new ThingHandler()), new OperationRunner(new FakeScopes()))->requiresIdempotencyKey());

        $refused = $call($tool, ['thing_id' => 't', 'amount' => '1']);

        self::assertTrue($refused->isError);
        self::assertSame(['error' => ['code' => 'idempotency_key_required', 'message' => IdempotencyKeyRequired::MESSAGE]], $refused->structuredContent);
        self::assertSame(0, $this->handler->runs);

        $done = $call($tool, ['thing_id' => 't', 'amount' => '1', 'idempotency_key' => 'pay-1']);

        self::assertFalse($done->isError, 'The refused call spent none of the one write.');
        self::assertSame(1, $this->handler->runs);
    }

    public function testAnotherWriteToolStillRunsWithoutAKey(): void
    {
        $handler = new ThingHandler();

        $result = ToolCalls::create()(new OperationTool(OperationDefinition::of($handler), new OperationRunner(new FakeScopes())), ['thing_id' => 't', 'name' => 'Lamp']);

        self::assertFalse($result->isError);
        self::assertNotNull($handler->input);
    }

    public function testTheToolSchemaRequiresTheKeyOnlyWhereDeclared(): void
    {
        $registry = new Registry();

        new ReadToolLoader([new FakeReadTool('foresi_read')], ToolCalls::create(), operations: $this->operations(), runner: new OperationRunner(new FakeScopes()))->load($registry);

        $keyed = $registry->getTool('foresi_pay_thing')->tool->inputSchema;
        self::assertSame(['thing_id', 'amount', 'idempotency_key'], $keyed['required'] ?? null);
        self::assertArrayHasKey('properties', $keyed);
        self::assertIsArray($keyed['properties']);
        self::assertIsArray($keyed['properties']['idempotency_key']);
        self::assertIsString($keyed['properties']['idempotency_key']['description']);
        self::assertStringStartsWith('Required. A unique string', $keyed['properties']['idempotency_key']['description']);

        $plain = $registry->getTool('foresi_change_thing')->tool->inputSchema;
        self::assertSame(['thing_id', 'name'], $plain['required'] ?? null);
        self::assertArrayHasKey('properties', $plain);
        self::assertIsArray($plain['properties']);
        self::assertIsArray($plain['properties']['idempotency_key']);
        self::assertIsString($plain['properties']['idempotency_key']['description']);
        self::assertStringStartsWith('Optional. A unique string', $plain['properties']['idempotency_key']['description']);
    }

    public function testTheDocsSayTheHeaderIsRequired(): void
    {
        $api = new OpenApi(['_context' => new Context()]);

        new OperationDocs($this->operations())->describe($api);

        $keyed = $this->header($this->operation($api, '/api/v1/things/{thingId}/payments', 'post'));
        self::assertTrue($keyed->required);
        self::assertStringStartsWith('Required: without it the request is refused with idempotency_key_required. A unique key per change', $keyed->description);
        $plain = $this->header($this->operation($api, '/api/v1/things/{thingId}', 'patch'));
        self::assertFalse($plain->required);
        self::assertStringStartsWith('A unique key per change', $plain->description);
    }

    private function operations(): Operations
    {
        return new Operations([new ThingHandler(), $this->handler], new InstalledLanguages(['en' => 'English'], 'en'));
    }

    /**
     * @param array<string, string> $server
     */
    private function request(array $server): Request
    {
        $request = Request::create('/api/v1/things/t/payments', 'POST', server: ['CONTENT_TYPE' => 'application/json'] + $server, content: '{"amount": "1"}');
        $request->attributes->set(OperationController::ATTRIBUTE, 'things.pay');
        $request->attributes->set('thingId', 't');

        return $request;
    }

    private function operation(OpenApi $api, string $path, string $method): OpenApiOperation
    {
        foreach ($api->paths as $item) {
            if ($item->path === $path) {
                return 'post' === $method ? $item->post : $item->patch;
            }
        }
        self::fail(\sprintf('No %s %s in the docs.', $method, $path));
    }

    private function header(OpenApiOperation $operation): Parameter
    {
        foreach ($operation->parameters as $parameter) {
            if ('Idempotency-Key' === $parameter->name) {
                return $parameter;
            }
        }
        self::fail('No Idempotency-Key header.');
    }
}
