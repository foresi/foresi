<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\ReceivedDocuments\Infrastructure\Mcp;

use Foresi\Shared\Contract\Mcp\ServerInstructions;

/**
 * What an MCP client is told about the received document tools.
 */
final readonly class ReceivedDocumentsMcpInstructions implements ServerInstructions
{
    public function instructions(): string
    {
        return 'Received documents: when you have the file, upload it. It is read in the background, so get the document again until its reading state is no longer reading. A person completes and records the draft in Foresi: do not record the same document a second time. Record one from its fields only when there is no file.';
    }
}
