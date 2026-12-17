<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Identity\Application\Provider;

enum ExternalIdentityChange: string
{
    case Linked = 'linked';
    case Unlinked = 'unlinked';
}
