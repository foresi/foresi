<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Tags\Contract;

use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;

/**
 * The lists of records that carry tags (since module API 3.19): where Tags offers
 * the filter by tags, on an instance with screens. The module that owns the
 * records implements this in Integration/Tags/, next to its TagTarget; its screens
 * never call Tags.
 */
#[AutoconfigureTag(self::TAG)]
interface TaggedLists
{
    public const string TAG = 'foresi.tags.tagged_lists';

    /**
     * @return array<string, TaggedList> by the list's key among the lists of Ui's column registry, such as "tasks"
     */
    public function taggedLists(): array;
}
