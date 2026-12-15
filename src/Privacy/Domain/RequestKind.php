<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Privacy\Domain;

/**
 * What a person asks the firm for (ADR 0058): a copy of their data (GDPR
 * Art. 15), the data in a machine-readable form (Art. 20), or its erasure
 * (Art. 17).
 */
enum RequestKind: string
{
    case Access = 'access';
    case Portability = 'portability';
    case Erasure = 'erasure';

    /**
     * @return list<string>
     */
    public static function values(): array
    {
        return array_map(static fn (self $kind): string => $kind->value, self::cases());
    }
}
