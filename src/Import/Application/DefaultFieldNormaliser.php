<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Import\Application;

use Foresi\Import\Contract\FieldDefinition;
use Foresi\Import\Contract\FieldNormaliser;
use Foresi\Import\Domain\NormalisationOptions;
use Foresi\Import\Domain\ValueNormaliser;

/**
 * The normaliser of the import with its default options, for other modules.
 */
final readonly class DefaultFieldNormaliser implements FieldNormaliser
{
    public function __construct(private ValueNormaliser $normaliser)
    {
    }

    public function normalise(FieldDefinition $field, string $raw): mixed
    {
        return $this->normaliser->normalise($field, $raw, new NormalisationOptions());
    }
}
