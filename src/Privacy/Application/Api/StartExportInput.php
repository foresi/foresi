<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Privacy\Application\Api;

use Foresi\Shared\Contract\Operation\Field;
use Foresi\Shared\Contract\Operation\Operation;

/**
 * The export of a request's data started over REST and MCP (ADR 0058).
 */
#[Operation(
    name: 'privacy.requests.export',
    method: 'POST',
    path: '/api/v1/privacy/requests/{requestId}/export',
    tool: 'foresi_export_privacy_request',
    scope: 'privacy:write',
    title: 'Generate the export of a privacy request',
    description: 'Starts generating the export of an open request in the background: one ZIP with every module\'s records about the person, their history, a readable README.html and the files. Get the request again until export.state is ready (or failed); an owner then downloads it, and it is kept 7 days. Owners only.',
    status: 202,
    response: 'PrivacyRequest',
    staffOnly: true,
)]
final readonly class StartExportInput
{
    public function __construct(
        #[Field('The id of the request.', format: 'uuid')]
        public string $requestId,
    ) {
    }
}
