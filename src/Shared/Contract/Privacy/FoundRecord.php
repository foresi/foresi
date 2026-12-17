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
 * A record the owner may choose to delete whole on erasure, rather than have
 * only the mentions in it replaced, is deletable, such as a file whose name
 * mentions the person; its label, such as the file's name, is what the owner
 * decides by (ErasureContext::deletes()).
 *
 * @since module API 3.21
 */
final readonly class FoundRecord
{
    public function __construct(
        public string $record,
        public string $id,
        public FoundBy $by,
        /** @since module API 4.1 */
        public ?string $label = null,
        /** @since module API 4.1 */
        public bool $deletable = false,
    ) {
        if ('' === $record || '' === $id) {
            throw new \InvalidArgumentException('A found record has a kind and an id.');
        }
    }
}
