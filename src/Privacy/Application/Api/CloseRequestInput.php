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
 * A request answered and closed by an owner over REST. Not an MCP tool.
 */
#[Operation(
    name: 'privacy.requests.close',
    method: 'POST',
    path: '/api/v1/privacy/requests/{requestId}/close',
    tool: 'foresi_close_privacy_request',
    scope: 'privacy:write',
    title: 'Close a privacy request',
    description: 'Closes a request of a person about their data once the firm has answered it, with a note of how. A closed request cannot be changed. Owners only.',
    response: 'PrivacyRequest',
    staffOnly: true,
    mcp: false,
)]
final readonly class CloseRequestInput
{
    public function __construct(
        #[Field('The id of the request.', format: 'uuid')]
        public string $requestId,
        #[Field('How the request was answered.', maxLength: PrivacyRequest::MAX_NOTE)]
        public ?string $note = null,
    ) {
    }
}
