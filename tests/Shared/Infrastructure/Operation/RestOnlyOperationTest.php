<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Tests\Shared\Infrastructure\Operation;

use Foresi\Shared\Infrastructure\Language\InstalledLanguages;
use Foresi\Shared\Infrastructure\Mcp\ReadToolLoader;
use Foresi\Shared\Infrastructure\Operation\OperationDocs;
use Foresi\Shared\Infrastructure\Operation\OperationRoutes;
use Foresi\Shared\Infrastructure\Operation\OperationRunner;
use Foresi\Shared\Infrastructure\Operation\Operations;
use Foresi\Tests\Shared\Infrastructure\Mcp\FakeReadTool;
use Foresi\Tests\Shared\Infrastructure\Mcp\FakeScopes;
use Foresi\Tests\Shared\Infrastructure\Mcp\ToolCalls;
use Mcp\Capability\Registry;
use OpenApi\Annotations\OpenApi;
use OpenApi\Annotations\Operation as OpenApiOperation;
use OpenApi\Context;
use PHPUnit\Framework\TestCase;

/**
 * An operation declared with mcp: false (module API 3.11) is a REST endpoint
 * only: it keeps its route and its OpenAPI entry, and no MCP tool is made of it.
 */
final class RestOnlyOperationTest extends TestCase
{
    public function testARestOnlyOperationIsNoMcpTool(): void
    {
        $registry = new Registry();

        new ReadToolLoader([new FakeReadTool('foresi_read')], ToolCalls::create(), operations: $this->operations(), runner: new OperationRunner(new FakeScopes()))->load($registry);

        self::assertTrue($registry->hasTool('foresi_change_thing'));
        self::assertFalse($registry->hasTool('foresi_rename_thing'));
    }

    public function testARestOnlyOperationKeepsItsRoute(): void
    {
        $routes = new OperationRoutes($this->operations())->load('.', OperationRoutes::TYPE);

        $route = $routes->get($this->operations()->get('things.rename')->route());
        self::assertNotNull($route);
        self::assertSame('/api/v1/things/{thingId}/name', $route->getPath());
        self::assertSame(['PATCH'], $route->getMethods());
    }

    public function testTheDocsSayARestOnlyOperationHasNoTool(): void
    {
        $api = new OpenApi(['_context' => new Context()]);

        new OperationDocs($this->operations())->describe($api);

        self::assertSame('Renames a thing. REST only: no MCP tool. Scope: things:write.', $this->operation($api, '/api/v1/things/{thingId}/name')->description);
        self::assertSame('Changes a thing. MCP tool: foresi_change_thing. Scope: things:write.', $this->operation($api, '/api/v1/things/{thingId}')->description);
    }

    private function operations(): Operations
    {
        return new Operations([new ThingHandler(), new RestOnlyThingHandler()], new InstalledLanguages(['en' => 'English'], 'en'));
    }

    private function operation(OpenApi $api, string $path): OpenApiOperation
    {
        foreach ($api->paths as $item) {
            if ($item->path === $path) {
                return $item->patch;
            }
        }
        self::fail(\sprintf('No path %s in the docs.', $path));
    }
}
