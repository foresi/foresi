<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Webhooks\Infrastructure\Mcp;

use Foresi\Shared\Contract\Mcp\ServerInstructions;

/**
 * What an MCP client is told about the webhook tools.
 */
final readonly class WebhooksMcpInstructions implements ServerInstructions
{
    public function instructions(): string
    {
        return 'Webhooks: ask the person before you delete an endpoint or rotate a secret. A secret is shown only in the answer that makes it.';
    }
}
