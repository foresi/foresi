<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Tags\Domain;

/**
 * The colour of a tag: one of the eight badge tones of the user interface, so a
 * tag never brings a colour outside the brand palette (Pipedrive's fixed palette).
 * Red is last: it is also the tone of what is wrong.
 */
enum TagColour: string
{
    case Blue = 'blue';
    case Green = 'green';
    case Purple = 'purple';
    case Amber = 'amber';
    case Teal = 'teal';
    case Pink = 'pink';
    case Red = 'red';
    case Gray = 'gray';

    /**
     * The colour of a new tag: the first not yet worn by a tag, gray when all are.
     *
     * @param list<self> $used
     */
    public static function next(array $used): self
    {
        foreach (self::cases() as $colour) {
            if (!\in_array($colour, $used, true)) {
                return $colour;
            }
        }

        return self::Gray;
    }
}
