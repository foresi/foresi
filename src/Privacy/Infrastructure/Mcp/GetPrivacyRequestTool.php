<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Privacy\Infrastructure\Mcp;

use Foresi\Privacy\Application\PrivacyRefused;
use Foresi\Privacy\Application\RequestReads;
use Foresi\Privacy\Infrastructure\Api\PrivacyJson;
use Foresi\Shared\Contract\Mcp\ReadTool;
use Foresi\Shared\Contract\Mcp\StaffOnlyTool;
use Foresi\Shared\Contract\Mcp\ToolOutput;
use Foresi\Shared\Contract\Mcp\ToolRefusal;
use Foresi\Shared\Contract\Mcp\ToolSchema;

/**
 * One request of a person about their data, as GET /api/v1/privacy/requests/{id} answers it.
 */
final readonly class GetPrivacyRequestTool implements ReadTool, StaffOnlyTool
{
    public function __construct(private RequestReads $reads)
    {
    }

    public function name(): string
    {
        return 'foresi_get_privacy_request';
    }

    public function title(): string
    {
        return 'Get a privacy request';
    }

    public function scope(): string
    {
        return 'privacy:read';
    }

    public function description(): string
    {
        return 'Returns one request of a person about their data with the state of its export (none, generating, ready, failed) and found, how many records of each kind every module keeps about the person. Call it again after foresi_export_privacy_request until export.state is ready; an owner downloads the export in Foresi. Owners only.';
    }

    public function staffOnly(): bool
    {
        return true;
    }

    public function inputSchema(): array
    {
        return [
            'type' => 'object',
            'properties' => ['request_id' => ToolSchema::idSchema('The id of the request.')],
            'required' => ['request_id'],
            'additionalProperties' => false,
        ];
    }

    public function call(array $arguments): ToolOutput
    {
        try {
            $view = $this->reads->one((string) ToolSchema::text($arguments, 'request_id'), true);
        } catch (PrivacyRefused $refused) {
            throw ToolRefusal::of($refused);
        }

        return new ToolOutput(PrivacyJson::request($view), \sprintf('A %s request, %s, due on %s; export %s.', $view->request->kind()->value, $view->request->state()->value, $view->request->dueOn()->format('Y-m-d'), $view->request->exportState()->value));
    }
}
