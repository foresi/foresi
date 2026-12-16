<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Ui\Contract;

use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;

/**
 * A module that says how the screens show some attributes of a list
 * (Foresi\Shared\Contract\View\ListAttributeSource): a cell of its own, such as a status
 * badge, a width or the tones of an enum. The data of an attribute is Shared's, so a list keeps
 * its fields and its columns without the screens; only how they look is the screens'.
 *
 * @since module API 4.4
 */
#[AutoconfigureTag(self::TAG)]
interface ColumnPresentation
{
    public const string TAG = 'foresi.ui.column_presentation';

    /**
     * @return iterable<ColumnLook> nothing for a list the module does not present
     */
    public function presentation(string $list): iterable;
}
