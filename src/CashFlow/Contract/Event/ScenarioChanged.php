<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\CashFlow\Contract\Event;

use Foresi\Shared\Contract\Event\DomainEvent;
use Foresi\Shared\Contract\Event\DomainEventPayload;
use Foresi\Shared\Contract\Event\EventSubject;

/**
 * A scenario of the plan was renamed, moved, or made the main one. Its name is no fact.
 */
#[DomainEvent('cash-flow.scenario.changed', version: 1)]
final readonly class ScenarioChanged implements DomainEventPayload
{
    public function __construct(
        public string $scenarioId,
        public string $firmId,
        public bool $main,
        public int $position,
    ) {
    }

    public function subject(): EventSubject
    {
        return new EventSubject('scenario', $this->scenarioId);
    }
}
