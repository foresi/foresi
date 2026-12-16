<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

use Foresi\Shared\Application\View\ListTables;
use Foresi\Tests\Ui\Support\ErrorProbeController;
use Foresi\Tests\Ui\Support\ShellProbeController;
use Foresi\Tests\Ui\Support\TestNavigationProvider;
use Foresi\Tests\Ui\Support\TestPersonPhotos;
use Foresi\Tests\Ui\Support\TestRowColumns;
use Foresi\Ui\Column\ListColumnRegistry;
use Foresi\Ui\Column\RememberedDisplay;
use Foresi\Ui\Contract\Field\CustomFieldForms;
use Foresi\Ui\Contract\ListColumns;
use Foresi\Ui\Contract\ListTables as ScreenListTables;
use Foresi\Ui\Contract\PersonPhotos;
use Foresi\Ui\Contract\RememberedDisplays;
use Foresi\Ui\Contract\Slot\SlotItems;
use Foresi\Ui\Contract\ViewBars;
use Foresi\Ui\Controller\CatalogueController;
use Foresi\Ui\Field\CustomFieldForm;
use Foresi\Ui\Slot\SlotRegistry;
use Foresi\Ui\View\ListTable;
use Foresi\Ui\View\ViewBar;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;

/*
 * The services of the Ui module, loaded by Foresi\Ui\UiBundle.
 */
return static function (ContainerConfigurator $container): void {
    $services = $container->services()->defaults()->autowire()->autoconfigure();
    // Integration code is registered by the kernel, only when its module is installed (ADR 0033).
    $services->load('Foresi\\Ui\\', '../')
        ->exclude(['../config/', '../Integration/', '../UiBundle.php', '../Controller/CatalogueController.php']);
    // The tables with views of the pages an integration adds to the interface (Shared\Application\View\ListTables).
    $services->alias(ListTables::class, ListTable::class);
    $services->alias(ScreenListTables::class, ListTable::class);
    // The ports of Ui's contract that the screens of the modules use (ADR 0033).
    $services->alias(ListColumns::class, ListColumnRegistry::class);
    $services->alias(RememberedDisplays::class, RememberedDisplay::class);
    $services->alias(ViewBars::class, ViewBar::class);
    $services->alias(SlotItems::class, SlotRegistry::class);
    $services->alias(CustomFieldForms::class, CustomFieldForm::class);

    if (\in_array($container->env(), ['dev', 'test', 'e2e'], true)) {
        // Development tool: registered, and so routable, outside production only.
        $services->set(CatalogueController::class);
    }
    if ('test' === $container->env()) {
        // Stands in for a plugin adding a sidebar item.
        $services->set(TestNavigationProvider::class);
        // Stands in for the module that keeps the people's photos.
        $services->set(TestPersonPhotos::class)->autoconfigure(false)->tag(PersonPhotos::TAG, ['priority' => 100]);
        $services->set(ShellProbeController::class);
        // Fails with a given status, for the error pages.
        $services->set(ErrorProbeController::class);
        // The Ui tests of the table read it from the container; no module of a Ui-only application uses it.
        $services->get(ListTable::class)->public();
        $services->set(TestRowColumns::class);
    }
};
