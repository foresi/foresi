<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Shared\Infrastructure\Operation;

/**
 * An operation declared with requiresIdempotencyKey was called without a key
 * (ADR 0032): REST answers 400 idempotency_key_required naming the
 * Idempotency-Key header, MCP the same code. Nothing ran, so nothing is kept.
 */
final class IdempotencyKeyRequired extends \DomainException
{
    public const string CODE = 'idempotency_key_required';
    public const string MESSAGE = 'This write needs an idempotency key, so that a retry is never taken for a second change: send a unique one per change, such as a UUID, and the same one when you retry it.';

    public function __construct()
    {
        parent::__construct(self::MESSAGE);
    }
}
