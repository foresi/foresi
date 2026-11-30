<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Contacts\Infrastructure\Mcp;

use Foresi\Shared\Contract\Mcp\ServerInstructions;

/**
 * What an MCP client is told about the contact tools.
 */
final readonly class ContactsMcpInstructions implements ServerInstructions
{
    public function instructions(): string
    {
        return 'Contacts: search for a contact before you create one. A contact with a registration number or VAT ID that another one has is refused as a duplicate with the ids it matched, so update that contact instead.';
    }
}
