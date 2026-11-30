<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Tests\Shared\Fixtures\Language;

use Foresi\Shared\Contract\Language\Language;
use Foresi\Shared\Contract\Language\LanguageSource;

/**
 * A source that needs the container, which does not exist yet when it is asked.
 */
final readonly class PackWithArgument implements LanguageSource
{
    public function __construct(private string $name)
    {
    }

    public function languages(): array
    {
        return [new Language('fr', $this->name)];
    }
}
