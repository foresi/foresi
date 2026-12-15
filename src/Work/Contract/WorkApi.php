<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Work\Contract;

/**
 * What of Work's REST API other modules name, such as the scope that reads
 * projects (since module API 4.0).
 */
final class WorkApi
{
    /** The scope of a token that reads projects and what hangs on them. */
    public const string READ_SCOPE = 'projects:read';

    /** The route of one project in the API, with the parameter "projectId". */
    public const string PROJECT = 'api_v1_project';

    private function __construct()
    {
    }
}
