<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Tests\Shared\Support;

use Foresi\Tags\TagsBundle;

/**
 * Tasks, projects, contacts, deals and products carry tags only when the Tags module is
 * installed, which none of those modules requires. A test that needs a tag is skipped
 * where it is not, as in the module subset of each of them.
 */
trait NeedsTags
{
    protected static function tagsInstalled(): bool
    {
        return class_exists(TagsBundle::class);
    }

    protected static function needsTags(): void
    {
        if (!self::tagsInstalled()) {
            self::markTestSkipped('The Tags module is not installed, so nothing carries tags.');
        }
    }
}
