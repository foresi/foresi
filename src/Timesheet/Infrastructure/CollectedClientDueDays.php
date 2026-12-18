<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Timesheet\Infrastructure;

use Foresi\Timesheet\Application\ClientDueDays;
use Symfony\Component\DependencyInjection\Attribute\AutowireIterator;

/**
 * The due days of the first ClientDueDays that gives them: the billing of
 * time (Integration/Invoicing) when Invoicing is installed. Without one, none.
 */
final readonly class CollectedClientDueDays implements ClientDueDays
{
    /**
     * @param iterable<ClientDueDays> $sources
     */
    public function __construct(
        #[AutowireIterator(ClientDueDays::TAG)]
        private iterable $sources,
    ) {
    }

    public function dueDays(array $clientIds): array
    {
        $days = [];
        foreach ($this->sources as $source) {
            // The first given wins.
            $days += $source->dueDays($clientIds);
        }

        return $days;
    }
}
