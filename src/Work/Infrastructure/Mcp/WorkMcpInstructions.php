<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Work\Infrastructure\Mcp;

use Foresi\Shared\Contract\Mcp\ServerInstructions;

/**
 * What an MCP client is told about the task and project tools.
 */
final readonly class WorkMcpInstructions implements ServerInstructions
{
    public function instructions(): string
    {
        return 'Tasks and projects: a task belongs to a project, so find the project first, and search for the task before you create one. A project may be shared with guests of other firms: send internal true with a comment that is only for the people of the organisation. Trashing a task trashes its subtasks too.';
    }
}
