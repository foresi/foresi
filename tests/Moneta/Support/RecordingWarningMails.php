<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Tests\Moneta\Support;

use Foresi\Moneta\Application\WarningMails;
use Foresi\Moneta\Domain\MonetaConnection;

/**
 * Keeps the warnings it was asked to mail, and says whether the owners were reached.
 */
final class RecordingWarningMails implements WarningMails
{
    /** @var list<string> "expiring:<days>" or "broken", in the order they went out */
    public array $sent = [];

    public function __construct(public bool $reaches = true, private readonly bool $throws = false)
    {
    }

    public function expiring(MonetaConnection $connection, int $days): bool
    {
        $this->sent[] = 'expiring:'.$days;
        if ($this->throws) {
            throw new \RuntimeException('The mail failed.');
        }

        return $this->reaches;
    }

    public function broken(MonetaConnection $connection): bool
    {
        $this->sent[] = 'broken';
        if ($this->throws) {
            throw new \RuntimeException('The mail failed.');
        }

        return $this->reaches;
    }
}
