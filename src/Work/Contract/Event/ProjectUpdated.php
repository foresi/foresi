<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Work\Contract\Event;

use Foresi\Shared\Contract\Event\DomainEvent;
use Foresi\Shared\Contract\Event\DomainEventPayload;
use Foresi\Shared\Contract\Event\EventSubject;

/**
 * A project's name, client, description, custom fields or tags were saved, from its
 * settings or the API; each save records one. The payload is thin (ADR 0030):
 * read the project itself for what it holds. It names the keys of the custom
 * fields that changed (ADR 0045), never their values; empty when none did. A change
 * of its tags (spec 36.18, since module API 3.22) records one of its own, which names
 * "tags" in changed.
 */
#[DomainEvent('work.project.updated', version: 1)]
final readonly class ProjectUpdated implements DomainEventPayload
{
    /** Its tags changed (since module API 3.22). */
    public const string TAGS = 'tags';

    /**
     * @param list<string> $customFields the keys of the custom fields that changed
     * @param list<string> $changed      what else changed of those it names, such as TAGS; empty for its own fields
     */
    public function __construct(
        public string $projectId,
        public array $customFields = [],
        public array $changed = [],
    ) {
    }

    public function subject(): EventSubject
    {
        return new EventSubject('project', $this->projectId);
    }
}
