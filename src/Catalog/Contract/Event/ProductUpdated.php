<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Catalog\Contract\Event;

use Foresi\Catalog\Contract\BillingKind;
use Foresi\Shared\Contract\Event\DomainEvent;
use Foresi\Shared\Contract\Event\DomainEventPayload;
use Foresi\Shared\Contract\Event\EventSubject;

/**
 * A product changed. The payload is thin (ADR 0030): read the
 * product itself for its name and price. It names the keys of the custom fields
 * that changed (ADR 0045), never their values; empty when none did. A change of
 * its tags (spec 36.18, since module API 3.22) names "tags" in changed.
 */
#[DomainEvent('catalog.product.updated', version: 1)]
final readonly class ProductUpdated implements DomainEventPayload
{
    /** Its tags changed (since module API 3.22). */
    public const string TAGS = 'tags';

    /**
     * @param list<string> $customFields the keys of the custom fields that changed
     * @param list<string> $changed      what else changed of those it names, such as TAGS; empty for its own fields
     */
    public function __construct(
        public string $productId,
        public BillingKind $billingKind,
        public array $customFields = [],
        public array $changed = [],
    ) {
    }

    public function subject(): EventSubject
    {
        return new EventSubject('product', $this->productId);
    }
}
