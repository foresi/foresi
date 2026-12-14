<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Work\Contract;

/**
 * The names of the screens of projects and tasks that code without screens and other modules link to, such as the time of a task (since module API 3.19). Their routes exist only with Ui installed: build the address with Shared's ScreenUrls.
 */
final class WorkScreens
{
    /** The list of projects. */
    public const string PROJECTS = 'app_projects';

    /** The page of one project, with the parameters "id" and an optional "tab". */
    public const string PROJECT = 'app_project';

    /** The trash of a project, with the parameter "id". */
    public const string PROJECT_TRASH = 'app_project_trash';

    /** The settings of a project, with the parameter "id". */
    public const string PROJECT_SETTINGS = 'app_project_settings';

    /** The page of one task, with the parameter "id". */
    public const string TASK = 'app_task';

    /** The notifications of the person. */
    public const string NOTIFICATIONS = 'app_notifications';

    /** The settings of the person's notifications. */
    public const string NOTIFICATION_SETTINGS = 'app_notification_settings';

    /** The signed link that turns off one kind of notification e-mail. */
    public const string UNSUBSCRIBE = 'app_notification_unsubscribe';

    /** What is shared with a guest of another firm. */
    public const string SHARED_WITH_ME = 'app_shared_with_me';

    /** The flash a screen sets to offer the undo of a change, as the task's page shows it. */
    public const string UNDO_FLASH = 'work_undo';

    private function __construct()
    {
    }
}
