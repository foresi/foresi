<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Deals\Infrastructure\Mcp;

use Foresi\Shared\Contract\Mcp\ServerInstructions;

/**
 * What an MCP client is told about the deal tools.
 */
final readonly class DealsMcpInstructions implements ServerInstructions
{
    public function instructions(): string
    {
        return 'Deals: a deal needs a client from the contacts. Take the ids of stages and lost reasons from the list of deal stages. Mark a deal won or lost only when the person says so. Values in different currencies are never added together.';
    }
}
