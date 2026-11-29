<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Invoicing\Contract;

/**
 * A machine-readable copy of a document: inside its PDF/A-3 when it is embedded,
 * and beside the PDF in the accountant's archive.
 *
 * Leaving out the format, the extension and whether it is embedded is deprecated
 * since module API 3.1 and means an embedded ISDOC file; module API 4.0 requires them.
 */
final readonly class ElectronicFile
{
    public string $format;
    public string $extension;

    /**
     * @param string $format    the key of the format that made it, such as "isdoc"
     * @param string $extension the extension of the file beside the PDF, without the dot, such as "isdoc" or "xml"
     * @param bool   $embed     whether the PDF/A-3 carries it, or it only travels beside the PDF
     */
    public function __construct(
        public string $name,
        public string $content,
        public string $mime,
        ?string $format = null,
        ?string $extension = null,
        public bool $embed = true,
    ) {
        if (null === $format || null === $extension) {
            trigger_deprecation('foresi/invoicing', '3.1', 'Creating an ElectronicFile without its format and extension is deprecated and means an ISDOC file; pass them, as module API 4.0 requires.');
        }
        $this->format = $format ?? 'isdoc';
        $this->extension = $extension ?? 'isdoc';
    }
}
