<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Shared\Contract\Language;

/**
 * A language Foresi can be shown in (ADR 0052): its ISO 639-1 code and its own
 * name, such as "de" and "Deutsch". Regional variants are not supported.
 */
final readonly class Language
{
    public function __construct(public string $code, public string $nativeName)
    {
        if (1 !== preg_match('/\A[a-z]{2}\z/', $code)) {
            throw new \InvalidArgumentException(\sprintf('"%s" is not an ISO 639-1 code such as "de".', $code));
        }
        if ('' === trim($nativeName)) {
            throw new \InvalidArgumentException(\sprintf('The language "%s" needs its native name.', $code));
        }
    }
}
