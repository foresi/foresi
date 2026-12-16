<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

use Foresi\Identity\Contract\GuestHome;
use Foresi\Work\Application\CreateRecurringTasks;
use Foresi\Work\Application\ManageComments;
use Foresi\Work\Application\ManageNotificationPreferences;
use Foresi\Work\Application\ManageNotifications;
use Foresi\Work\Application\ManageProjects;
use Foresi\Work\Application\ManageRecurringTasks;
use Foresi\Work\Application\ManageSections;
use Foresi\Work\Application\ManageSharing;
use Foresi\Work\Application\ManageTasks;
use Foresi\Work\Application\ManageTaskStars;
use Foresi\Work\Application\ManageWorkflow;
use Foresi\Work\Application\NotificationQueries;
use Foresi\Work\Application\PurgeDeletedComments;
use Foresi\Work\Application\PurgeDeletedTasks;
use Foresi\Work\Application\RecurringTasks;
use Foresi\Work\Application\SharedWorkVisibility;
use Foresi\Work\Application\TaskHistory;
use Foresi\Work\Application\WorkQueries;
use Foresi\Work\Application\WorkTaskIntake;
use Foresi\Work\Application\WorkVisibility;
use Foresi\Work\Contract\ProjectDirectory;
use Foresi\Work\Contract\TaskDirectory;
use Foresi\Work\Contract\TaskIntake;
use Foresi\Work\Contract\TaskPurge;
use Foresi\Work\Infrastructure\Directory\WorkProjectDirectory;
use Foresi\Work\Infrastructure\Directory\WorkTaskDirectory;
use Foresi\Work\Infrastructure\Doctrine\DoctrineNotificationQueries;
use Foresi\Work\Infrastructure\Doctrine\DoctrineRecurringTasks;
use Foresi\Work\Infrastructure\Doctrine\DoctrineWorkQueries;
use Foresi\Work\Infrastructure\Identity\SharedWorkGuestHome;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;

use function Symfony\Component\DependencyInjection\Loader\Configurator\tagged_iterator;

/*
 * The services of the Work module, loaded by Foresi\Work\WorkBundle.
 */
return static function (ContainerConfigurator $container): void {
    $services = $container->services()->defaults()->autowire()->autoconfigure();
    // Integration code is registered by the kernel, only when its module is installed (ADR 0033).
    $services->load('Foresi\\Work\\', '../')
        ->exclude(['../config/', '../Integration/', '../migrations/', '../WorkBundle.php']);

    // Seconds between a mention or an assignment and its e-mail, skipped if read in the inbox meanwhile.
    $container->parameters()->set('app.notification_mail_delay', 120);

    // What other modules keep of a task lets go of it before the task is deleted for good.
    $purgeTasks = $services->set(PurgeDeletedTasks::class)->arg('$purges', tagged_iterator(TaskPurge::TAG));

    // The tables of the labels wait one release for their drop, mapped by no entity (spec 36.18).

    // A guest's first page is the work shared with them.
    $services->alias(GuestHome::class, SharedWorkGuestHome::class);

    if ('test' === $container->env()) {
        // Only the screens use them, so without Ui the container drops them; the tests use them directly.
        foreach ([ManageNotifications::class, ManageNotificationPreferences::class] as $service) {
            $services->set($service)->public();
        }
        $services->alias(NotificationQueries::class, DoctrineNotificationQueries::class)->public();
        // The tests drive the work services directly; the screens come next.
        foreach ([
            ManageProjects::class, ManageSections::class, ManageWorkflow::class, ManageTasks::class,
            TaskHistory::class, ManageComments::class, PurgeDeletedComments::class, ManageSharing::class,
            ManageTaskStars::class, ManageRecurringTasks::class, CreateRecurringTasks::class,
        ] as $service) {
            $services->set($service)->public();
        }
        $purgeTasks->public();
        $services->alias(RecurringTasks::class, DoctrineRecurringTasks::class)->public();
        $services->alias(WorkVisibility::class, SharedWorkVisibility::class)->public();
        $services->alias(WorkQueries::class, DoctrineWorkQueries::class)->public();
        // Contracts only other modules use, reached by the Work tests as such a module would.
        $services->alias(TaskIntake::class, WorkTaskIntake::class)->public();
        $services->alias(TaskDirectory::class, WorkTaskDirectory::class)->public();
        $services->alias(ProjectDirectory::class, WorkProjectDirectory::class)->public();
    }

    if ('e2e' === $container->env()) {
        // Public handles for tests/e2e/seed.php.
        $services->alias('e2e.manage_projects', ManageProjects::class)->public();
        $services->alias('e2e.manage_sections', ManageSections::class)->public();
        $services->alias('e2e.manage_tasks', ManageTasks::class)->public();
        $services->alias('e2e.manage_comments', ManageComments::class)->public();
        $services->alias('e2e.manage_sharing', ManageSharing::class)->public();
    }
};
