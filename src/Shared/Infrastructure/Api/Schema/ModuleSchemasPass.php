<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Shared\Infrastructure\Api\Schema;

use Foresi\Shared\Domain\Module\ModuleNamespace;
use Foresi\Shared\Infrastructure\Module\ModuleBundle;
use Symfony\Component\Config\Resource\FileExistenceResource;
use Symfony\Component\Config\Resource\FileResource;
use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;

/**
 * Reads the OpenAPI schemas of every installed module (ADR 0052), in the
 * order the kernel registers the modules, and hands them to ModuleSchemas.
 * Two modules naming one schema stop the build.
 */
final class ModuleSchemasPass implements CompilerPassInterface
{
    public function process(ContainerBuilder $container): void
    {
        if (!$container->hasDefinition(ModuleSchemas::class)) {
            return;
        }
        $bundles = $container->getParameter('kernel.bundles');
        $metadata = $container->getParameter('kernel.bundles_metadata');
        $schemas = [];
        $owners = [];
        foreach ($bundles as $name => $class) {
            if (!is_subclass_of($class, ModuleBundle::class)) {
                continue;
            }
            $file = $metadata[$name]['path'].'/'.ModuleSchemaFile::PATH;
            $container->addResource(new FileExistenceResource($file));
            if (!is_file($file)) {
                continue;
            }
            $container->addResource(new FileResource($file));
            $namespace = ModuleNamespace::ofBundle($class);
            $module = $namespace->id()->value;
            foreach (ModuleSchemaFile::read($file, $namespace) as $schema => $definition) {
                if (isset($owners[$schema])) {
                    throw new \LogicException(\sprintf('The modules "%s" and "%s" both name the OpenAPI schema "%s". A schema has one owner.', $owners[$schema], $module, $schema));
                }
                $owners[$schema] = $module;
                $schemas[$schema] = $definition;
            }
        }
        $container->getDefinition(ModuleSchemas::class)->setArgument('$schemas', $schemas);
    }
}
