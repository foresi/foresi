<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Tests\Identity\Support;

use Foresi\Shared\Application\Sealer;
use Foresi\Shared\Application\SealerUnavailable;

/**
 * Seals by marking, so a test sees what was sealed; without a key it seals and opens nothing.
 */
final class PlainSealer implements Sealer
{
    public function __construct(public bool $configured = true)
    {
    }

    public function seal(#[\SensitiveParameter] string $secret): string
    {
        if (!$this->configured) {
            throw new SealerUnavailable('No key.');
        }

        return 'sealed:'.$secret;
    }

    public function open(string $sealed): string
    {
        if (!$this->configured || !str_starts_with($sealed, 'sealed:')) {
            throw new SealerUnavailable('No key opens it.');
        }

        return substr($sealed, 7);
    }

    public function isConfigured(): bool
    {
        return $this->configured;
    }
}
