<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Shared\Infrastructure\Mcp;

use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Reference;

/**
 * Has the MCP server say what the installed modules contribute (ADR 0052). A
 * configurator runs after the bundle's own setInstructions(), which the
 * configuration leaves empty.
 */
final class McpInstructionsPass implements CompilerPassInterface
{
    private const string BUILDER = 'mcp.server.default.builder';

    public function process(ContainerBuilder $container): void
    {
        if (!$container->hasDefinition(self::BUILDER)) {
            return;
        }
        $container->getDefinition(self::BUILDER)->setConfigurator([new Reference(McpInstructions::class), 'configure']);
    }
}
