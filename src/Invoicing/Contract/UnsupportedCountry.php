<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Invoicing\Contract;

/**
 * No installed country module has invoicing rules for the country (since module API 4.0).
 */
final class UnsupportedCountry extends \DomainException
{
    public static function for(string $countryCode): self
    {
        return new self(\sprintf('No invoicing rules for country "%s".', $countryCode));
    }
}
