<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Tests\Tags\Domain;

use Foresi\Tags\Domain\TagColour;
use PHPUnit\Framework\TestCase;

final class TagColourTest extends TestCase
{
    public function testANewTagTakesTheFirstColourNoTagHas(): void
    {
        self::assertSame(TagColour::Blue, TagColour::next([]));
        self::assertSame(TagColour::Purple, TagColour::next([TagColour::Blue, TagColour::Green]));
        self::assertSame(TagColour::Green, TagColour::next([TagColour::Blue, TagColour::Purple]));
    }

    public function testOnceEveryColourIsTakenANewTagIsGray(): void
    {
        $taken = [TagColour::Blue, TagColour::Green, TagColour::Purple, TagColour::Amber, TagColour::Teal, TagColour::Pink, TagColour::Red];

        self::assertSame(TagColour::Gray, TagColour::next($taken));
        self::assertSame(TagColour::Gray, TagColour::next(TagColour::cases()));
    }
}
