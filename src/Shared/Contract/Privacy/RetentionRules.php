<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Shared\Contract\Privacy;

use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;

/**
 * The retention periods of a country, which a country module gives (tag
 * foresi.privacy.retention_rules): Foresi uses those of the country of the
 * firm's address.
 *
 * @since module API 4.2
 */
#[AutoconfigureTag(self::TAG)]
interface RetentionRules
{
    public const string TAG = 'foresi.privacy.retention_rules';

    /** The country, as ISO 3166-1 alpha-2, such as "CZ". */
    public function country(): string;

    /** How long a record of this kind is kept, or null when this country's law sets no period for it. */
    public function period(RetainedDocument $document): ?RetentionPeriod;
}
