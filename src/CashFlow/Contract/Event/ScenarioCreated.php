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
 * A scenario of the plan was created, empty or as a copy of another. Its name is no fact.
 */
#[DomainEvent('cash-flow.scenario.created', version: 1)]
final readonly class ScenarioCreated implements DomainEventPayload
{
    public function __construct(
        public string $scenarioId,
        public string $firmId,
    ) {
    }

    public function subject(): EventSubject
    {
        return new EventSubject('scenario', $this->scenarioId);
    }
}
