<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Invoicing\Application;

/**
 * A file a message carries, such as the PDF of a document sent on an installation
 * without the page a link would open. The name becomes a header parameter, so it
 * cannot break a line.
 */
final readonly class MailAttachment
{
    public function __construct(public string $name, public string $bytes, public string $contentType = 'application/pdf')
    {
        if ('' === $name || 1 === preg_match('/[\x00-\x1F\x7F]/', $name.$contentType)) {
            throw new \InvalidArgumentException('An attachment needs a name without a line break or a control character.');
        }
    }

    /**
     * The file name of a document by its number, as the public page names its download.
     */
    public static function documentFileName(string $number): string
    {
        $name = trim((string) preg_replace('/[^A-Za-z0-9._-]+/', '-', $number), '-.');

        return ('' === $name ? 'document' : $name).'.pdf';
    }
}
