<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Privacy\Application;

use Foresi\Privacy\Domain\PrivacyRequest;

/**
 * A request as the screens, REST and MCP show it: the request, how its person
 * is named, who handles it, whether it is overdue, and, when asked, what each
 * module keeps about the person.
 */
final readonly class RequestView
{
    /**
     * @param list<Finding>|null $found what the modules keep, by module and record kind; null when not asked
     */
    public function __construct(
        public PrivacyRequest $request,
        public ?string $subjectName,
        public ?string $handlerName,
        public bool $overdue,
        public ?array $found = null,
    ) {
    }
}
