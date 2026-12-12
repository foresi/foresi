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
 * A scenario of the plan was deleted; its planned items stay in their other scenarios.
 */
#[DomainEvent('cash-flow.scenario.deleted', version: 1)]
final readonly class ScenarioDeleted implements DomainEventPayload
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
