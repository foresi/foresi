<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Shared\Contract\Privacy;

/**
 * The erasure a module takes part in (ADR 0058): the request it answers and
 * its time, the same for every module.
 *
 * @since module API 3.21
 */
final readonly class ErasureContext
{
    public function __construct(
        public string $requestId,
        public \DateTimeImmutable $at,
    ) {
    }
}
