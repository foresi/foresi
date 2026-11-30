<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Shared\Infrastructure\Markdown;

use League\CommonMark\Node\Inline\AbstractInline;

/**
 * "[text](kind:UUID)" in Markdown: the text, and the record it refers to.
 */
final class RecordReference extends AbstractInline
{
    public function __construct(
        public readonly string $text,
        public readonly string $kind,
        public readonly string $id,
    ) {
        parent::__construct();
    }
}
