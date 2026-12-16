<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Timesheet\Infrastructure\Api;

/**
 * One page of time read by cursor, for the REST API and MCP alike.
 */
final readonly class TimePage
{
    /**
     * @param list<array<string, mixed>> $items
     */
    public function __construct(public array $items, public ?string $nextAfter)
    {
    }
}
