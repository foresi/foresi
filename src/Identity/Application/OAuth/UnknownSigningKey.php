<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Identity\Application\OAuth;

/**
 * A client assertion signed with a key that is not in the key set Foresi has:
 * the client may have rotated its keys, so they are read again once.
 */
final class UnknownSigningKey extends \RuntimeException
{
}
