<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Tests\Shared\Infrastructure\Mcp;

use Foresi\Shared\Domain\Module\ModuleGraph;
use Foresi\Shared\Domain\Module\ModuleId;
use Foresi\Shared\Domain\Module\ModuleKind;
use Foresi\Shared\Domain\Module\ModuleManifest;
use Foresi\Shared\Infrastructure\Mcp\McpInstructions;
use Foresi\Shared\Infrastructure\Mcp\McpInstructionsPass;
use Foresi\Shared\SharedBundle;
use Foresi\Tests\Shared\Infrastructure\Mcp\Instructions\Anchors;
use Foresi\Tests\Shared\Infrastructure\Mcp\Instructions\Boats;
use Foresi\Tests\Shared\Infrastructure\Mcp\Instructions\Shared;
use Mcp\Server;
use Mcp\Server\Builder;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Definition;

/**
 * How the instructions of the MCP server are put together from the paragraphs
 * of the modules (ADR 0052). McpServerTest checks that both handshakes carry them.
 */
final class McpInstructionsTest extends TestCase
{
    public function testSharedComesFirstAndAModuleAfterThoseItRequires(): void
    {
        $instructions = new McpInstructions([
            new Anchors\Paragraph(),
            new Boats\Cargo\Paragraph(),
            new Boats\Paragraph(),
            new Shared\Paragraph(),
        ], $this->graph(
            $this->module('anchors', 'Anchors', 'boats'),
            $this->module('boats', 'Boats'),
            $this->module('cargo', 'Boats\\Cargo', 'anchors'),
            $this->module('shared', 'Shared'),
        ));

        self::assertSame("Shared.\n\nBoats.\n\nAnchors.\n\nBoats/Cargo.", $instructions->text());
    }

    public function testAParagraphOfNoInstalledModuleComesLast(): void
    {
        $instructions = new McpInstructions(
            [new Anchors\Paragraph(), new Boats\Paragraph()],
            $this->graph($this->module('boats', 'Boats'), $this->module('shared', 'Shared')),
        );

        self::assertSame("Boats.\n\nAnchors.", $instructions->text());
    }

    public function testParagraphsOfOneModuleKeepTheOrderOfTheirClasses(): void
    {
        $graph = $this->graph($this->module('boats', 'Boats'));
        $paragraphs = [new Boats\Paragraph(), new Boats\Cargo\Paragraph()];

        self::assertSame("Boats/Cargo.\n\nBoats.", new McpInstructions($paragraphs, $graph)->text());
        self::assertSame("Boats/Cargo.\n\nBoats.", new McpInstructions(array_reverse($paragraphs), $graph)->text());
    }

    public function testConfiguresTheBuilderOfTheServer(): void
    {
        $container = $this->container();
        $container->getDefinition('mcp.server.default.builder')->addMethodCall('setInstructions', [null]);
        new McpInstructionsPass()->process($container);

        $builder = $container->get('mcp.server.default.builder');

        self::assertInstanceOf(Builder::class, $builder);
        self::assertSame('Boats.', new \ReflectionProperty(Builder::class, 'instructions')->getValue($builder));
    }

    public function testLeavesAnApplicationWithoutTheServerAlone(): void
    {
        $container = new ContainerBuilder();
        $before = array_keys($container->getDefinitions());

        new McpInstructionsPass()->process($container);

        self::assertSame($before, array_keys($container->getDefinitions()));
    }

    public function testTheSharedBundleRegistersThePass(): void
    {
        $container = new ContainerBuilder();
        new SharedBundle()->build($container);

        $passes = array_map(static fn (object $pass): string => $pass::class, $container->getCompilerPassConfig()->getBeforeOptimizationPasses());
        self::assertContains(McpInstructionsPass::class, $passes);
    }

    private function container(): ContainerBuilder
    {
        $container = new ContainerBuilder();
        $container->setDefinition('mcp.server.default.builder', new Definition(Builder::class)->setFactory([Server::class, 'builder']));
        $container->set(McpInstructions::class, new McpInstructions([new Boats\Paragraph()], $this->graph()));

        return $container;
    }

    private function graph(ModuleManifest ...$modules): ModuleGraph
    {
        return new ModuleGraph(array_values($modules));
    }

    private function module(string $id, string $namespace, string ...$requires): ModuleManifest
    {
        return new ModuleManifest(ModuleId::of($id), ModuleKind::Module, 'foresi/'.$id, __NAMESPACE__.'\\Instructions\\'.$namespace.'\\', array_values(array_map(ModuleId::of(...), $requires)), []);
    }
}
