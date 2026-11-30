<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Tests\Shared\Infrastructure\Mcp\Instructions\Boats\Cargo;

use Foresi\Shared\Contract\Mcp\ServerInstructions;

final readonly class Paragraph implements ServerInstructions
{
    public function instructions(): string
    {
        return 'Boats/Cargo.';
    }
}
