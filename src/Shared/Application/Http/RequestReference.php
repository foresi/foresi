<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Shared\Application\Http;

/**
 * The short reference of the request, command or message being handled, which every log
 * record of it carries. A person who sees an error sends it to whoever runs Foresi, who finds
 * the error in the log by it.
 */
interface RequestReference
{
    public function value(): string;
}
