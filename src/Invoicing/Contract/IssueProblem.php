<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Invoicing\Contract;

/**
 * One reason a document cannot be saved: the field it belongs to, the translation
 * key of what is wrong and the parameters of that message.
 *
 * Since module API 4.0.
 */
final readonly class IssueProblem
{
    /**
     * @param array<string, string> $parameters
     */
    public function __construct(public string $field, public string $key, public array $parameters = [])
    {
    }
}
