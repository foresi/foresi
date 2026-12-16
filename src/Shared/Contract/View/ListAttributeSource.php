<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Shared\Contract\View;

use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;

/**
 * A module that declares the attributes of a list, such as "invoicing.invoices": every
 * attribute a person can show of its rows, which of them show by default, and how its query
 * sorts and filters by them (spec DS1), with or without the screens. Another module may add
 * attributes to a list it does not own; the list's module passes its rows, and a contributed
 * attribute reads its value from the row it is given, so the list never links to the
 * contributing module.
 *
 * @since module API 4.1
 */
#[AutoconfigureTag(self::TAG)]
interface ListAttributeSource
{
    public const string TAG = 'foresi.shared.list_attribute_source';

    /**
     * @return iterable<ListAttribute> nothing for a list the source does not fill
     */
    public function attributes(string $list): iterable;
}
