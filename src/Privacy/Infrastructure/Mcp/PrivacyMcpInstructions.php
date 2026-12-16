<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Privacy\Infrastructure\Mcp;

use Foresi\Shared\Contract\Mcp\ServerInstructions;

/**
 * What an agent should know about the tools of Privacy.
 */
final readonly class PrivacyMcpInstructions implements ServerInstructions
{
    public function instructions(): string
    {
        return 'Privacy: requests of people about their data are an owner\'s to decide. You may read them and start an export, never record, close or erase one. An export is generated in the background: get the request until its export is ready; an owner downloads it in Foresi.';
    }
}
