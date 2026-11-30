<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\DocumentTemplates\Infrastructure\Column;

use Foresi\DocumentTemplates\Domain\Document;

/**
 * A document as a row of the documents of a record: the document, the name of its type, its
 * status as a badge and the day it was made, as the screen words them.
 */
final readonly class RecordDocumentRow
{
    /**
     * @param array{label: string, tone: string} $status
     */
    public function __construct(
        public Document $document,
        public string $type,
        public array $status,
        public string $created,
    ) {
    }
}
