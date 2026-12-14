<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Shared\Contract\Privacy;

/**
 * A record of a module about a data subject (ADR 0058): its kind, as the
 * module names it, such as "invoice", its id and why it was found.
 *
 * @since module API 3.21
 */
final readonly class FoundRecord
{
    public function __construct(
        public string $record,
        public string $id,
        public FoundBy $by,
    ) {
        if ('' === $record || '' === $id) {
            throw new \InvalidArgumentException('A found record has a kind and an id.');
        }
    }
}
