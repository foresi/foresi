<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Identity\Application;

/**
 * What the list of known breaches said about a password. Unavailable is told
 * apart from Clear so the check at sign-in is tried again at the next one
 * instead of counting as done.
 */
enum BreachCheck
{
    case Breached;
    case Clear;
    case Unavailable;
}
