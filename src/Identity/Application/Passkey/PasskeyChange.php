<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Identity\Application\Passkey;

/**
 * What happened to a passkey that the person is told of by e-mail.
 */
enum PasskeyChange: string
{
    case Added = 'added';
    case Removed = 'removed';
}
