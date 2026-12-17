<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Timesheet\Integration\Inbox;

use Foresi\Work\Contract\ProjectDirectory;
use Foresi\Work\Contract\ProjectSummary;

/**
 * The projects of the client an inbox item is matched to: the company, or the
 * person when the mail names no company.
 */
final readonly class ClientProjects
{
    public function __construct(private ProjectDirectory $projects)
    {
    }

    /**
     * @return list<ProjectSummary> the client's active projects the person sees, by name; none for an item without a client
     */
    public function of(?string $contactId, ?string $companyId): array
    {
        $client = $companyId ?? $contactId;

        return null === $client ? [] : $this->projects->ofClient($client);
    }

    /**
     * The choices of a project field, project id to name: the client's active
     * projects, or all the active projects the person sees when the client has
     * none (or the mail is matched to nobody), so a project can always be picked.
     *
     * @return array<string, string>
     */
    public function choices(?string $contactId, ?string $companyId): array
    {
        $projects = $this->of($contactId, $companyId);
        $choices = [];
        foreach ([] === $projects ? $this->projects->all() : $projects as $project) {
            $choices[$project->id] = $project->name;
        }

        return $choices;
    }
}
