<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Country\Integration\Invoicing\Europe;

/**
 * A Peppol electronic address: the code of its scheme (EAS) and the identifier in it.
 */
final readonly class PeppolAddress
{
    /** What an identifier may hold (Peppol Policy for use of identifiers 4.4.0, POLICY 1). */
    private const string IDENTIFIER = '/^[A-Za-z0-9._~-]{1,130}\z/';

    private function __construct(public string $scheme, public string $id)
    {
    }

    /**
     * Null when either part is missing or the identifier is none; spaces, as a person
     * types them, are taken out.
     */
    public static function of(?string $scheme, ?string $id): ?self
    {
        $id = (string) preg_replace('/\s+/u', '', $id ?? '');

        return null !== $scheme && '' !== $scheme && 1 === preg_match(self::IDENTIFIER, $id) ? new self($scheme, $id) : null;
    }
}
