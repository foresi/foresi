<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Privacy\Application;

use Foresi\Shared\Contract\Privacy\DataSubject;
use Foresi\Shared\Contract\Privacy\FoundRecords;
use Foresi\Shared\Contract\Privacy\PersonalDataSource;
use Foresi\Shared\Domain\Module\ModuleNamespace;
use Foresi\Shared\Infrastructure\Module\InstalledModules;

/**
 * The PersonalDataSource of every installed module (ADR 0058), each under the
 * id of the module whose namespace holds it, such as "work" or "acme-fleet".
 */
final class Sources
{
    /** @var array<string, PersonalDataSource>|null by module id, in the order of the ids */
    private ?array $byModule = null;

    /**
     * @param iterable<PersonalDataSource> $sources
     */
    public function __construct(private readonly iterable $sources, private readonly InstalledModules $modules)
    {
    }

    /**
     * @return array<string, PersonalDataSource> by module id, sorted by it
     */
    public function all(): array
    {
        if (null === $this->byModule) {
            $graph = $this->modules->graph();
            $byModule = [];
            foreach ($this->sources as $source) {
                $module = $this->moduleOf($source::class, $graph->all());
                if (isset($byModule[$module])) {
                    throw new \LogicException(\sprintf('The module %s has two personal data sources, %s and %s; one module keeps one.', $module, $byModule[$module]::class, $source::class));
                }
                $byModule[$module] = $source;
            }
            ksort($byModule);
            $this->byModule = $byModule;
        }

        return $this->byModule;
    }

    /**
     * What every module keeps about the subject.
     *
     * @return array<string, FoundRecords> by module id, only the modules that found something
     */
    public function find(DataSubject $subject): array
    {
        $found = [];
        foreach ($this->all() as $module => $source) {
            $records = $source->find($subject);
            if (!$records->isEmpty()) {
                $found[$module] = $records;
            }
        }

        return $found;
    }

    /**
     * The installed module with the longest namespace that holds the class;
     * for a class of none, such as a fixture of the tests, the id its first two
     * namespace segments give.
     *
     * @param list<\Foresi\Shared\Domain\Module\ModuleManifest> $modules
     */
    private function moduleOf(string $class, array $modules): string
    {
        $owner = null;
        foreach ($modules as $module) {
            if ($module->owns($class) && (null === $owner || \strlen($module->namespace) > \strlen($owner->namespace))) {
                $owner = $module;
            }
        }
        if (null !== $owner) {
            return $owner->id->value;
        }
        $segments = explode('\\', $class);

        return ModuleNamespace::of($segments[0].'\\'.($segments[1] ?? '').'\\')->id()->value;
    }
}
