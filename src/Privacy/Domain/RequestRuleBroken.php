<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Privacy\Domain;

/**
 * A rule of a request the change would break, with a stable reason and the
 * field it is about.
 */
final class RequestRuleBroken extends \DomainException
{
    public function __construct(public readonly string $reason, public readonly ?string $field, string $message)
    {
        parent::__construct($message);
    }
}
