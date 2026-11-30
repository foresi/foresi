<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Tests\Shared\Infrastructure\Api\Schema;

use Foresi\Shared\Domain\Module\ModuleGraph;
use Foresi\Shared\Domain\Module\ModuleId;
use Foresi\Shared\Domain\Module\ModuleNamespace;
use Foresi\Shared\Infrastructure\Api\Schema\ModuleSchemaFile;
use Foresi\Shared\Infrastructure\Module\InstalledModules;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * Every $ref of the OpenAPI document resolves, with whichever modules are
 * installed (ADR 0052), and a module's schemas refer only to its own, to
 * Shared's and to those of the modules it requires.
 */
final class OpenApiReferencesTest extends WebTestCase
{
    private const string PREFIX = '#/components/schemas/';

    public function testEveryReferenceOfTheDocumentResolves(): void
    {
        $client = self::createClient();
        $client->request('GET', '/api/v1/openapi.json');
        self::assertResponseIsSuccessful();
        $document = json_decode((string) $client->getResponse()->getContent(), true, flags: \JSON_THROW_ON_ERROR);
        self::assertIsArray($document);
        self::assertIsArray($document['components'] ?? null);
        $schemas = $document['components']['schemas'] ?? [];
        self::assertIsArray($schemas);

        $missing = array_values(array_unique(array_filter($this->references($document), static fn (string $name): bool => !isset($schemas[$name]))));

        self::assertSame([], $missing, 'Every $ref names a schema of the document.');
    }

    public function testTheSchemasOfAModuleReachOnlyItsOwnSharedsAndThoseOfTheModulesItRequires(): void
    {
        $root = self::getContainer()->getParameter('kernel.project_dir');
        $graph = new InstalledModules($root)->graph();
        $owners = [];
        $files = [];
        foreach ($graph->all() as $module) {
            $file = $this->fileOf($module->namespace);
            if (null === $file) {
                continue;
            }
            $files[$module->id->value] = ModuleSchemaFile::read($file, ModuleNamespace::of($module->namespace));
            foreach (array_keys($files[$module->id->value]) as $name) {
                $owners[$name] = $module->id->value;
            }
        }
        self::assertArrayHasKey('shared', $files);

        $wrong = [];
        foreach ($files as $module => $schemas) {
            $allowed = ['shared' => true, $module => true] + array_fill_keys($this->required($graph, $module), true);
            foreach ($this->references($schemas) as $name) {
                // Generated from the field registry (ADR 0045): <Record>CustomFields.
                if (str_ends_with($name, 'CustomFields')) {
                    continue;
                }
                if (!isset($owners[$name]) || !isset($allowed[$owners[$name]])) {
                    $wrong[] = \sprintf('%s refers to %s (%s)', $module, $name, $owners[$name] ?? 'nobody');
                }
            }
        }

        self::assertSame([], array_values(array_unique($wrong)));
    }

    /**
     * @param array<mixed> $node
     *
     * @return list<string>
     */
    private function references(array $node): array
    {
        $found = [];
        array_walk_recursive($node, static function (mixed $value, int|string $key) use (&$found): void {
            if ('$ref' === $key && \is_string($value) && str_starts_with($value, self::PREFIX)) {
                $found[] = substr($value, \strlen(self::PREFIX));
            }
        });

        return $found;
    }

    /**
     * The modules $module requires, and theirs.
     *
     * @return list<string>
     */
    private function required(ModuleGraph $graph, string $module): array
    {
        $seen = [];
        $queue = [$module];
        while ([] !== $queue) {
            $id = array_shift($queue);
            foreach ($graph->get(ModuleId::of($id))->requires as $required) {
                if (!isset($seen[$required->value]) && $graph->has($required)) {
                    $seen[$required->value] = true;
                    $queue[] = $required->value;
                }
            }
        }

        return array_keys($seen);
    }

    private function fileOf(string $namespace): ?string
    {
        foreach (self::getContainer()->getParameter('kernel.bundles_metadata') as $metadata) {
            if (rtrim($metadata['namespace'], '\\').'\\' === $namespace) {
                $file = $metadata['path'].'/'.ModuleSchemaFile::PATH;

                return is_file($file) ? $file : null;
            }
        }

        return null;
    }
}
