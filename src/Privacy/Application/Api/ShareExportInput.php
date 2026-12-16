<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Privacy\Application\Api;

use Foresi\Shared\Contract\Operation\Field;
use Foresi\Shared\Contract\Operation\Operation;

/**
 * An owner shares a reviewed export with the person over REST only (GDPR
 * Art. 15(4)): releasing data to a person is the owner's decision, so there is
 * no MCP tool.
 */
#[Operation(
    name: 'privacy.requests.share_export',
    method: 'POST',
    path: '/api/v1/privacy/requests/{requestId}/export/share',
    tool: 'foresi_share_privacy_export',
    scope: 'privacy:write',
    title: 'Share the export of a privacy request with the person',
    description: 'Lets the person of the request download its ready export from their profile, once an owner has reviewed it: the export holds colleagues\' text that mentions the person (GDPR Art. 15(4)). The person downloads it until it expires; a new export is not shared until it is shared again. The request must be about a user. Owners only; REST only.',
    response: 'PrivacyRequest',
    staffOnly: true,
    mcp: false,
)]
final readonly class ShareExportInput
{
    public function __construct(
        #[Field('The id of the request.', format: 'uuid')]
        public string $requestId,
    ) {
    }
}
