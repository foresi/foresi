<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Moneta\Domain;

/**
 * Whether the token of a connection is still good for reading the bank.
 */
enum ConnectionState: string
{
    case Active = 'active';
    case Rejected = 'rejected';
    case Expired = 'expired';
}
