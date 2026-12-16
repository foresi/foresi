<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Identity\Application\Provider;

/**
 * Why a person was sent to a provider: to sign in, or, signed in already, to link their account there.
 */
enum AttemptPurpose: string
{
    case SignIn = 'sign_in';
    case Link = 'link';
}
