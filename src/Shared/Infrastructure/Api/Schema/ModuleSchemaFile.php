<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Shared\Infrastructure\Api\Schema;

use Foresi\Shared\Domain\Module\ModuleNamespace;
use Symfony\Component\Yaml\Yaml;

/**
 * The OpenAPI schemas a module brings in config/api/schemas.yaml at its root
 * (ADR 0052): components.schemas and nothing else. The schemas of a module
 * outside Foresi start with its id in StudlyCase, such as AcmeFleetVehicle, so
 * two vendors never name one schema.
 */
final class ModuleSchemaFile
{
    /** The file, relative to the module's root. */
    public const string PATH = 'config/api/schemas.yaml';

    private const string NAME = '/^[A-Z][A-Za-z0-9]*$/';

    private function __construct()
    {
    }

    /**
     * The schemas of the file, by name.
     *
     * @return array<string, array<mixed>>
     *
     * @throws \LogicException a file that holds anything but components.schemas, or a name the module may not use
     */
    public static function read(string $file, ModuleNamespace $namespace): array
    {
        $id = $namespace->id()->value;
        $content = Yaml::parseFile($file);
        if (!\is_array($content) || ['components'] !== array_keys($content) || !\is_array($content['components']) || ['schemas'] !== array_keys($content['components']) || !\is_array($content['components']['schemas'])) {
            throw new \LogicException(\sprintf('The OpenAPI schemas of the module "%s" (%s) hold only components.schemas; paths, info and security come from elsewhere.', $id, $file));
        }
        $prefix = $namespace->own() ? '' : $namespace->id()->directory();
        $schemas = [];
        foreach ($content['components']['schemas'] as $name => $schema) {
            $name = (string) $name;
            if (1 !== preg_match(self::NAME, $name) || !\is_array($schema)) {
                throw new \LogicException(\sprintf('The module "%s" names an OpenAPI schema "%s": a name is StudlyCase and its schema an object (%s).', $id, $name, $file));
            }
            if ('' !== $prefix && (!str_starts_with($name, $prefix) || $name === $prefix)) {
                throw new \LogicException(\sprintf('The module "%s" names an OpenAPI schema "%s": a schema of a module outside Foresi starts with its id, such as "%sItem" (%s).', $id, $name, $prefix, $file));
            }
            $schemas[$name] = $schema;
        }

        return $schemas;
    }
}
