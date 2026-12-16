<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Deals\Contract\Event;

use Foresi\Deals\Contract\SalesRecords;
use Foresi\Shared\Contract\Event\DomainEvent;
use Foresi\Shared\Contract\Event\DomainEventPayload;
use Foresi\Shared\Contract\Event\EventSubject;

/**
 * A deal changed: its title, description, client, owner or contact persons, a line or
 * a link. The payload is thin (ADR 0030): read the deal itself for its title,
 * client and lines. It names the keys of the custom fields that changed (ADR 0045),
 * never their values; empty when none did. A change of its tags (spec 36.18, since
 * module API 3.22) names "tags" in changed.
 */
#[DomainEvent('deals.deal.updated', version: 1)]
final readonly class DealUpdated implements DomainEventPayload
{
    /** Its tags changed (since module API 3.22). */
    public const string TAGS = 'tags';

    /**
     * @param string       $status       open, won or lost, after the change
     * @param list<string> $customFields the keys of the custom fields that changed
     * @param list<string> $changed      what else changed of those it names, such as TAGS; empty for its own fields
     */
    public function __construct(
        public string $dealId,
        public string $status,
        public string $stageId,
        public array $customFields = [],
        public array $changed = [],
    ) {
    }

    public function subject(): EventSubject
    {
        return new EventSubject(SalesRecords::KIND, $this->dealId);
    }
}
