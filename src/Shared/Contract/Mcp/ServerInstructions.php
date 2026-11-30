<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Shared\Contract\Mcp;

use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;

/**
 * One paragraph of the MCP server's instructions, about the tools of the module
 * that implements it (ADR 0052). A client reads the instructions when it
 * connects: Shared's paragraph first, then those of the installed modules in
 * dependency order. A module whose tools need no advice implements none.
 */
#[AutoconfigureTag(self::TAG)]
interface ServerInstructions
{
    public const string TAG = 'foresi.shared.mcp_instructions';

    /**
     * Plain English, one paragraph on one line, at most 400 characters, no markup.
     */
    public function instructions(): string;
}
