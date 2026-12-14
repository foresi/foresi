<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Instance\Infrastructure\Upgrade;

use Doctrine\Migrations\DependencyFactory;
use Doctrine\Migrations\Metadata\ExecutedMigration;
use Doctrine\Migrations\MigratorConfiguration;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * The migrations of an upgrade: what the database executed against what this
 * code ships, and the run of the pending ones in one go.
 *
 * An executed version this code does not know is one of two things. In the
 * namespace of an installed module's migrations it was made by a newer Foresi:
 * the database is ahead of the code, and an upgrade refuses. In a namespace
 * no installed module has, its module was removed: its tables stay, and so do
 * its rows of the history.
 */
final readonly class UpgradeMigrations
{
    public function __construct(
        #[Autowire(service: 'doctrine.migrations.dependency_factory')]
        private DependencyFactory $migrations,
    ) {
    }

    /**
     * Executed versions of installed modules that this code does not have.
     *
     * @return list<string>
     */
    public function newer(): array
    {
        return array_values(array_filter($this->unavailable(), $this->installed(...)));
    }

    /**
     * Executed versions whose module is no longer installed.
     *
     * @return list<string>
     */
    public function ofRemovedModules(): array
    {
        return array_values(array_filter($this->unavailable(), fn (string $version): bool => !$this->installed($version)));
    }

    /**
     * The versions still to run, in the order they run.
     *
     * @return list<string>
     */
    public function pending(): array
    {
        $this->migrations->getMetadataStorage()->ensureInitialized();

        return array_values(array_map(
            static fn (\Doctrine\Migrations\Metadata\AvailableMigration $migration): string => (string) $migration->getVersion(),
            $this->migrations->getMigrationStatusCalculator()->getNewMigrations()->getItems(),
        ));
    }

    /**
     * The newest executed version, or null on a database that never migrated.
     */
    public function current(): ?string
    {
        $this->migrations->getMetadataStorage()->ensureInitialized();
        $executed = $this->migrations->getMetadataStorage()->getExecutedMigrations();
        $last = null;
        // In the order the code runs them; a version the code lacks cannot be placed and is left out.
        foreach ($this->migrations->getMigrationPlanCalculator()->getMigrations()->getItems() as $migration) {
            if ($executed->hasMigration($migration->getVersion())) {
                $last = (string) $migration->getVersion();
            }
        }

        return $last;
    }

    /**
     * Runs every pending migration in one transaction: all of them or none.
     *
     * @return list<string> the versions run
     */
    public function migrate(): array
    {
        $this->migrations->getMetadataStorage()->ensureInitialized();
        $latest = $this->migrations->getVersionAliasResolver()->resolveVersionAlias('latest');
        $plan = $this->migrations->getMigrationPlanCalculator()->getPlanUntilVersion($latest);
        if (0 === \count($plan)) {
            return [];
        }
        $this->migrations->getMigrator()->migrate($plan, new MigratorConfiguration()->setAllOrNothing(true));

        return array_values(array_map(static fn (\Doctrine\Migrations\Metadata\MigrationPlan $item): string => (string) $item->getVersion(), $plan->getItems()));
    }

    /**
     * @return list<string>
     */
    private function unavailable(): array
    {
        $this->migrations->getMetadataStorage()->ensureInitialized();

        return array_values(array_map(
            static fn (ExecutedMigration $migration): string => (string) $migration->getVersion(),
            $this->migrations->getMigrationStatusCalculator()->getExecutedUnavailableMigrations()->getItems(),
        ));
    }

    private function installed(string $version): bool
    {
        $namespace = substr($version, 0, (int) strrpos($version, '\\'));

        return \array_key_exists($namespace, $this->migrations->getConfiguration()->getMigrationDirectories());
    }
}
