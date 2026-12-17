<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Privacy\Domain;

/**
 * Whether the firm still has to answer a request.
 */
enum RequestState: string
{
    case Open = 'open';
    case Closed = 'closed';
}
