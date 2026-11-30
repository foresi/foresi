<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Country\Integration\Invoicing\Europe;

use Symfony\Component\DependencyInjection\Attribute\AutowireIterator;

/**
 * The unit of a line, which a person types, as a code of UN/ECE Recommendation 20. A
 * unit no words know, and none at all, is "one" (C62).
 */
final readonly class UnitCodes
{
    public const string ONE = 'C62';

    /**
     * @param iterable<UnitWords> $words
     */
    public function __construct(
        #[AutowireIterator(UnitWords::TAG)]
        private iterable $words = [],
    ) {
    }

    public function of(string $unit): string
    {
        $unit = mb_strtolower(rtrim(trim($unit), '.'));
        foreach ($this->words as $words) {
            $code = $words->code($unit);
            if (null !== $code) {
                return $code;
            }
        }

        return self::ONE;
    }
}
