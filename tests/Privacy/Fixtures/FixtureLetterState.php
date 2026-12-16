<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Tests\Privacy\Fixtures;

enum FixtureLetterState: string
{
    case Draft = 'draft';
    case Sent = 'sent';

    /** A letter the firm still uses, such as a template: the owner chooses whether it goes. */
    case InUse = 'in_use';
}
