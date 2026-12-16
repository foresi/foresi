<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Timesheet\Application;

use Foresi\Timesheet\Domain\ProjectTimeSetting;
use Foresi\Work\Contract\ProjectRef;

/**
 * Where the time settings of projects are kept.
 */
interface ProjectTimeSettingStore
{
    /**
     * @return ProjectTimeSetting|null null for a project whose settings were never changed
     */
    public function setting(ProjectRef $project): ?ProjectTimeSetting;

    /**
     * The settings of several projects in one read.
     *
     * @param list<ProjectRef> $projects
     *
     * @return array<string, ProjectTimeSetting> by project id; a project whose settings were never changed is missing
     */
    public function settingsOf(array $projects): array;

    public function add(ProjectTimeSetting $setting): void;

    /**
     * Whether time logged on the project is billable unless said otherwise.
     */
    public function billsByDefault(ProjectRef $project): bool;
}
