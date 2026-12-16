<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Shared\Contract\View;

use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;

/**
 * A list another list may relate to (spec DS6): the row its attributes' expressions read, as
 * "<entity> <alias>", so a relation to one of its records reads them in that row, correlated
 * with what the relating record points to, and the relating module never names the entity.
 *
 * @since module API 4.2
 */
#[AutoconfigureTag(self::TAG)]
interface ListRelationTarget
{
    public const string TAG = 'foresi.shared.list_relation_target';

    /**
     * The row of the list, such as "Foresi\Party\Domain\Party p"; null for a list the source does not fill.
     */
    public function root(string $list): ?string;
}
