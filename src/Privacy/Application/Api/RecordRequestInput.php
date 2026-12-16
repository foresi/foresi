<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Privacy\Application\Api;

use Foresi\Shared\Contract\Operation\Field;
use Foresi\Shared\Contract\Operation\Operation;

/**
 * A request of a person about their data, recorded by an owner over REST
 * (ADR 0058). Not an MCP tool: an agent does not decide a person's request.
 */
#[Operation(
    name: 'privacy.requests.record',
    method: 'POST',
    path: '/api/v1/privacy/requests',
    tool: 'foresi_record_privacy_request',
    scope: 'privacy:write',
    title: 'Record a privacy request',
    description: 'Records a request of a person about their data: access (a copy, GDPR Art. 15), portability (a machine-readable copy, Art. 20) or erasure (Art. 17), about a contact who is a person or a sole trader, a user, or both. It is due one month after the day it was received. Owners only.',
    status: 201,
    response: 'PrivacyRequest',
    staffOnly: true,
    mcp: false,
)]
final readonly class RecordRequestInput
{
    public function __construct(
        #[Field('What the person asks for.', enum: ['access', 'portability', 'erasure'])]
        public string $kind,
        #[Field('The contact the person is, a person or a sole trader.', format: 'uuid')]
        public ?string $partyId = null,
        #[Field('The user the person is, staff or guest. A guest linked to a contact brings the contact too.', format: 'uuid')]
        public ?string $userId = null,
        #[Field('The day the request was received, YYYY-MM-DD; left out, today.', format: 'date')]
        public ?string $receivedOn = null,
    ) {
    }
}
