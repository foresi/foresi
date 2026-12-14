<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Shared\Infrastructure\Module;

use Foresi\Shared\Domain\Module\GraphProblem;
use Foresi\Shared\Domain\Module\ModuleGraph;
use Foresi\Shared\Domain\Module\ModuleId;
use Foresi\Shared\Domain\Module\ModuleManifest;

/**
 * The installed modules as plain data, the same for the console and for MCP.
 */
final class ModulesView
{
    /**
     * @param list<ModuleIntegration> $integrations
     *
     * @return array{modules: list<array{id: string, kind: string, package: string, requires: list<string>, optional: list<string>, scopes: list<string>}>, integrations: list<array{module: string, uses: string, namespace: string, loaded: bool, with?: string}>, problems: list<string>}
     */
    public static function toArray(ModuleGraph $graph, array $integrations = []): array
    {
        return [
            'modules' => array_map(static fn (ModuleManifest $module): array => [
                'id' => $module->id->value,
                'kind' => $module->kind->value,
                'package' => $module->package,
                'requires' => self::ids($module->requires),
                'optional' => self::ids($module->optional),
                'scopes' => $module->scopes,
            ], $graph->all()),
            'integrations' => array_map(static fn (ModuleIntegration $integration): array => [
                'module' => $integration->module->value,
                'uses' => $integration->uses->value,
                'namespace' => $integration->namespace,
                'loaded' => $integration->loaded,
                // The screens of an integration need Ui as well.
                ...($integration->with instanceof ModuleId ? ['with' => $integration->with->value] : []),
            ], $integrations),
            'problems' => array_map(static fn (GraphProblem $problem): string => $problem->code, $graph->problems()),
        ];
    }

    /**
     * The problems of the graph the application does not accept.
     *
     * @param list<string> $accepted
     *
     * @return list<string>
     */
    public static function unaccepted(ModuleGraph $graph, array $accepted): array
    {
        return array_values(array_filter(
            self::toArray($graph)['problems'],
            static fn (string $code): bool => !\in_array($code, $accepted, true),
        ));
    }

    /**
     * @param list<ModuleId> $ids
     *
     * @return list<string> sorted
     */
    private static function ids(array $ids): array
    {
        $values = array_map(static fn (ModuleId $id): string => $id->value, $ids);
        sort($values, \SORT_STRING);

        return $values;
    }
}
