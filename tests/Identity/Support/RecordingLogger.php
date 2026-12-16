<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Tests\Identity\Support;

use Psr\Log\AbstractLogger;

/**
 * Keeps every record as one line of its level, message and context.
 */
final class RecordingLogger extends AbstractLogger
{
    /** @var list<string> */
    public array $records = [];

    public function log(mixed $level, string|\Stringable $message, array $context = []): void
    {
        $this->records[] = (\is_string($level) ? $level : 'log').' '.$message.' '.json_encode($context, \JSON_THROW_ON_ERROR);
    }
}
