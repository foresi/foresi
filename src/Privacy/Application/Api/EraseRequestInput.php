<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Privacy\Application\Api;

use Foresi\Shared\Contract\Operation\Field;
use Foresi\Shared\Contract\Operation\Operation;

/**
 * The erasure of a request's person over REST only (ADR 0058, D4): an agent
 * never erases irreversibly, so there is no MCP tool.
 */
#[Operation(
    name: 'privacy.requests.erase',
    method: 'POST',
    path: '/api/v1/privacy/requests/{requestId}/erasure',
    tool: 'foresi_erase_privacy_request',
    scope: 'privacy:write',
    title: 'Erase the person of a privacy request',
    description: 'Erases the data of the person of an open request for erasure, in every module at once, for good: each record erased (its personal data replaced by [erased]), deleted, or retained unchanged on a legal basis until a day, such as an issued invoice. Get GET /api/v1/privacy/requests/{requestId}/erasure first, which shows what this does without changing anything. The request stays open; close it once the person is answered. Owners only; REST only.',
    destructive: true,
    response: 'PrivacyErasure',
    staffOnly: true,
    mcp: false,
    requiresIdempotencyKey: true,
)]
final readonly class EraseRequestInput
{
    public function __construct(
        #[Field('The id of the request.', format: 'uuid')]
        public string $requestId,
    ) {
    }
}
