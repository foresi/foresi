<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Privacy\Application\Api;

use Foresi\Privacy\Domain\PrivacyRequest;
use Foresi\Shared\Contract\Operation\Field;
use Foresi\Shared\Contract\Operation\Operation;

/**
 * The deadline of a request extended by an owner over REST. Not an MCP tool.
 */
#[Operation(
    name: 'privacy.requests.extend',
    method: 'POST',
    path: '/api/v1/privacy/requests/{requestId}/extend',
    tool: 'foresi_extend_privacy_request',
    scope: 'privacy:write',
    title: 'Extend the deadline of a privacy request',
    description: 'Extends the deadline of an open request by one or two months, at most two in all, when the request is complex or there are many (GDPR Art. 12(3)). The reason is required: the person must be told it within the first month. Owners only.',
    response: 'PrivacyRequest',
    staffOnly: true,
    mcp: false,
)]
final readonly class ExtendRequestInput
{
    public function __construct(
        #[Field('The id of the request.', format: 'uuid')]
        public string $requestId,
        #[Field('How many months to add, 1 or 2.')]
        public int $months,
        #[Field('Why the deadline is extended.', maxLength: PrivacyRequest::MAX_NOTE)]
        public string $reason,
    ) {
    }
}
