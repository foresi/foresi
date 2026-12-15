<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Shared\Infrastructure\Logging;

use Foresi\Shared\Application\Http\RequestReference;
use Monolog\Attribute\AsMonologProcessor;
use Monolog\LogRecord;
use Monolog\Processor\ProcessorInterface;
use Symfony\Contracts\Service\ResetInterface;

/**
 * A short random reference of the request, command or message being handled, on every log
 * record as extra.request_id. The error page of a failed request shows it, so a person can send
 * it to whoever runs Foresi, who finds the error in the log by it. It is made on first use and
 * forgotten between the requests and messages a long-running process handles (kernel.reset).
 */
#[AsMonologProcessor]
final class RequestId implements RequestReference, ProcessorInterface, ResetInterface
{
    private ?string $value = null;

    public function value(): string
    {
        return $this->value ??= bin2hex(random_bytes(6));
    }

    public function __invoke(LogRecord $record): LogRecord
    {
        return $record->with(extra: ['request_id' => $this->value()] + $record->extra);
    }

    public function reset(): void
    {
        $this->value = null;
    }
}
