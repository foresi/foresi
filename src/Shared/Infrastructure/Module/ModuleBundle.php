<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Shared\Infrastructure\Module;

use Foresi\Shared\Domain\Module\ModuleGraph;
use Foresi\Shared\Domain\Module\ModuleId;
use Foresi\Shared\Domain\Module\ModuleNamespace;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Symfony\Component\HttpKernel\Bundle\AbstractBundle;

/**
 * The bundle of a module: <namespace><Module>Bundle at the module's root,
 * such as Foresi\CashFlow\CashFlowBundle or Acme\Fleet\AcmeFleetBundle, named
 * in extra.foresi.bundle of its composer.json. The kernel registers the
 * bundle of every installed module, so being installed is still the only
 * switch. The bundle knows its module's namespace, id and names from its own
 * class (ModuleNamespace): the extension alias foresi_cash_flow or acme_fleet,
 * the asset namespace @foresi/cash-flow or @acme-fleet.
 *
 * The bundle loads the module's own services from config/services.php and
 * prepends what the module owns in the configuration of other bundles: the
 * Doctrine mapping of its entities, the Messenger routing of its messages,
 * its Stimulus controllers and whatever {@see prepend()} adds. Templates
 * (@<Module>) and translations are found by Symfony itself. The application's own configuration
 * is merged after the bundles', so it can still override any of it.
 *
 * An integration, Integration/<Other>/ (ADR 0033), may hold templates/,
 * translations/ and assets/controllers/ of its own. The bundle registers
 * them only when <Other> is installed: the templates under the module's
 * namespace (@<Module>), so a screen keeps its template names wherever it
 * lives, the translations in the messages domain, and the controllers like
 * the module's own (ADR 0038).
 *
 * @api part of the module API (ADR 0044): every module extends it, and it and its protected hooks change only as the module API allows
 */
abstract class ModuleBundle extends AbstractBundle
{
    private ?ModuleGraph $installed = null;

    public function __construct()
    {
        $this->extensionAlias = $this->namespace()->alias();
    }

    /**
     * The module's id in StudlyCase, such as "CashFlow" or "AcmeFleet": the
     * name of its Doctrine mapping and of its templates (@CashFlow).
     */
    final public function module(): string
    {
        return $this->id()->directory();
    }

    /**
     * The module's id, such as "cash-flow" for Foresi\CashFlow\ or "acme-fleet" for Acme\Fleet\.
     */
    final public function id(): ModuleId
    {
        return $this->namespace()->id();
    }

    /**
     * The module's namespace, where the bundle class sits.
     */
    final public function namespace(): ModuleNamespace
    {
        return ModuleNamespace::ofBundle(static::class);
    }

    /**
     * The module's root, where the bundle class sits; Symfony's default is
     * the parent of a src/ directory, which a module has none of.
     */
    public function getPath(): string
    {
        return $this->path ??= \dirname((string) new \ReflectionClass(static::class)->getFileName());
    }

    /**
     * @param array<mixed> $config
     */
    public function loadExtension(array $config, ContainerConfigurator $container, ContainerBuilder $builder): void
    {
        $container->import($this->getPath().'/config/services.php');
    }

    public function prependExtension(ContainerConfigurator $container, ContainerBuilder $builder): void
    {
        $module = $this->module();
        $namespace = $this->namespace()->value;
        if ($this->hasEntities('Domain')) {
            $builder->prependExtensionConfig('doctrine', ['orm' => ['mappings' => [$module => [
                'type' => 'attribute',
                'is_bundle' => false,
                'dir' => $this->getPath().'/Domain',
                'prefix' => $namespace.'Domain',
                'alias' => $module,
            ]]]]);
        }
        // A value the module publishes and also stores, such as the frozen party of a document.
        if ($this->hasEntities('Contract')) {
            $builder->prependExtensionConfig('doctrine', ['orm' => ['mappings' => [$module.'Contract' => [
                'type' => 'attribute',
                'is_bundle' => false,
                'dir' => $this->getPath().'/Contract',
                'prefix' => $namespace.'Contract',
                'alias' => $module.'Contract',
            ]]]]);
        }
        // The module's migrations, ordered across modules by ModuleVersionComparator (ADR 0034).
        $migrations = $this->getPath().'/migrations';
        if (is_dir($migrations) && $builder->hasExtension('doctrine_migrations')) {
            $builder->prependExtensionConfig('doctrine_migrations', ['migrations_paths' => [
                $namespace.'Migrations' => $migrations,
            ]]);
        }
        $this->prependControllers($builder, $this->getPath().'/assets/controllers', '');
        $this->prependIntegrations($builder);
        // Other modules' entities name the module's entities by interfaces of its contract (plan 36.10).
        $resolved = $this->resolvedEntities();
        if ([] !== $resolved) {
            $builder->prependExtensionConfig('doctrine', ['orm' => ['resolve_target_entities' => $resolved]]);
        }
        $routing = $this->messageRouting();
        if ([] !== $routing) {
            $builder->prependExtensionConfig('framework', ['messenger' => ['routing' => $routing]]);
        }
        $this->prepend($container, $builder);
    }

    /**
     * The transport of each message class of this module.
     *
     * @return array<class-string, string>
     */
    protected function messageRouting(): array
    {
        return [];
    }

    /**
     * The entity of this module behind each interface of its contract that other
     * modules' entities map an association to, such as Work's ProjectRef. Doctrine
     * resolves the interface to the entity, so other modules never name the entity.
     *
     * @return array<class-string, class-string>
     */
    protected function resolvedEntities(): array
    {
        return [];
    }

    /**
     * Further configuration the module adds to other bundles, such as a
     * Doctrine type or a middleware.
     */
    protected function prepend(ContainerConfigurator $container, ContainerBuilder $builder): void
    {
    }

    /**
     * Whether the integration of this module with $module is loaded: the
     * manifest lists $module as optional and $module is installed. A bundle
     * uses it in {@see prepend()} for configuration that only an integration
     * needs, such as a firewall for screens that exist only with Ui.
     */
    final protected function integrationLoaded(string $module, ContainerBuilder $builder): bool
    {
        $graph = $this->installedModules($builder);
        $own = $this->id();
        if (!$graph->has($own) || !$graph->has(ModuleId::of($module))) {
            return false;
        }

        return [] !== array_filter($graph->get($own)->optional, static fn (ModuleId $optional): bool => $optional->value === $module);
    }

    /**
     * The installed modules; a test bundle replaces them with its own graph.
     */
    protected function installedModules(ContainerBuilder $builder): ModuleGraph
    {
        return $this->installed ??= new InstalledModules($builder->getParameter('kernel.project_dir'))->graph();
    }

    /**
     * Registers the templates, translations and Stimulus controllers of each
     * loaded integration of this module.
     */
    private function prependIntegrations(ContainerBuilder $builder): void
    {
        if (!is_dir($this->getPath().'/'.ModuleIntegrations::DIRECTORY)) {
            return;
        }
        $graph = $this->installedModules($builder);
        foreach (new ModuleIntegrations()->ofModule($graph->get($this->id()), $this->getPath(), $graph) as $integration) {
            if (!$integration->loaded) {
                continue;
            }
            $templates = $integration->directory.'/templates';
            if (is_dir($templates) && $builder->hasExtension('twig')) {
                $builder->prependExtensionConfig('twig', ['paths' => [$templates => $this->module()]]);
            }
            $translations = $integration->directory.'/translations';
            if (is_dir($translations)) {
                $builder->prependExtensionConfig('framework', ['translator' => ['paths' => [$translations]]]);
            }
            $this->prependControllers($builder, $integration->directory.'/assets/controllers', '/'.$integration->uses->value.(null === $integration->with ? '' : '/'.$integration->with->value));
        }
    }

    /**
     * Maps Stimulus controllers under the module's asset namespace, the
     * module's own such as "@foresi/cash-flow" or "@acme-fleet", followed by
     * "/<other>" for an integration's, and adds the directory to the controllers Stimulus loads. A controller
     * keeps the name its file gives it, so board_controller.js is still
     * "board".
     */
    private function prependControllers(ContainerBuilder $builder, string $controllers, string $suffix): void
    {
        if (!is_dir($controllers) || !$builder->hasExtension('stimulus')) {
            return;
        }
        $namespace = $this->namespace()->assets().$suffix;
        $builder->prependExtensionConfig('framework', ['asset_mapper' => ['paths' => [$controllers => $namespace]]]);
        $builder->prependExtensionConfig('stimulus', ['controller_paths' => [$controllers]]);
    }

    /**
     * Whether the directory, Domain/ or Contract/, holds a Doctrine entity or
     * embeddable, so the module needs a mapping of it.
     */
    private function hasEntities(string $directory): bool
    {
        $domain = $this->getPath().'/'.$directory;
        if (!is_dir($domain)) {
            return false;
        }
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($domain, \FilesystemIterator::SKIP_DOTS)) as $file) {
            if ($file instanceof \SplFileInfo && 'php' === $file->getExtension()
                && 1 === preg_match('/#\[ORM\\\\(Entity|Embeddable)\b/', (string) file_get_contents($file->getPathname()))) {
                return true;
            }
        }

        return false;
    }
}
