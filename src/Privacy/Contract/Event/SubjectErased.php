<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Privacy\Contract\Event;

use Foresi\Shared\Contract\Event\DomainEvent;
use Foresi\Shared\Contract\Event\DomainEventPayload;
use Foresi\Shared\Contract\Event\EventSubject;

/**
 * A person's data was erased on their request (ADR 0058, GDPR Art. 17 and
 * 19): a system that received it, such as a webhook endpoint, erases its own
 * copy of the contacts and users named. Ids only.
 *
 * @since module API 4.1
 */
#[DomainEvent('privacy.subject.erased', version: 1)]
final readonly class SubjectErased implements DomainEventPayload
{
    /**
     * @param list<string> $partyIds the contacts that are the person
     * @param list<string> $userIds  the users that are the person
     */
    public function __construct(
        public string $requestId,
        public array $partyIds,
        public array $userIds,
    ) {
    }

    public function subject(): EventSubject
    {
        return new EventSubject('privacy_request', $this->requestId);
    }
}
