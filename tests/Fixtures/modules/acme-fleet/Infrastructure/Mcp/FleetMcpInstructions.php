<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Acme\Fleet\Infrastructure\Mcp;

use Foresi\Shared\Contract\Mcp\ServerInstructions;

/**
 * What an MCP client is told about the tools of the fleet.
 */
final readonly class FleetMcpInstructions implements ServerInstructions
{
    public function instructions(): string
    {
        return 'Fleet: list the vehicles before you add one. A plate is in the fleet once.';
    }
}
