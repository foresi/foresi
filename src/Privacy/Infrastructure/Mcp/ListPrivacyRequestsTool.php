<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Privacy\Infrastructure\Mcp;

use Foresi\Privacy\Application\PrivacyRefused;
use Foresi\Privacy\Application\RequestReads;
use Foresi\Privacy\Domain\RequestState;
use Foresi\Privacy\Infrastructure\Api\PrivacyJson;
use Foresi\Shared\Contract\Mcp\ReadTool;
use Foresi\Shared\Contract\Mcp\StaffOnlyTool;
use Foresi\Shared\Contract\Mcp\ToolOutput;
use Foresi\Shared\Contract\Mcp\ToolRefusal;
use Foresi\Shared\Contract\Mcp\ToolSchema;

/**
 * The requests of people about their data, as GET /api/v1/privacy/requests answers them.
 */
final readonly class ListPrivacyRequestsTool implements ReadTool, StaffOnlyTool
{
    public function __construct(private RequestReads $reads)
    {
    }

    public function name(): string
    {
        return 'foresi_list_privacy_requests';
    }

    public function title(): string
    {
        return 'List privacy requests';
    }

    public function scope(): string
    {
        return 'privacy:read';
    }

    public function description(): string
    {
        return 'Returns the requests of people about their data (access, portability, erasure), {items}, each {id, kind, state, subject (party_id, user_id, name), received_on, due_on, overdue, extension, export (state, ready_at, expires_at)}: all of them by due day, or only the open or the closed ones (the last closed first) when state says so. Owners only. Read only: an owner records and closes requests in Foresi.';
    }

    public function staffOnly(): bool
    {
        return true;
    }

    public function inputSchema(): array
    {
        return [
            'type' => 'object',
            'properties' => ['state' => ToolSchema::choiceSchema(['open', 'closed'], 'open or closed; left out, all.')],
            'additionalProperties' => false,
        ];
    }

    public function call(array $arguments): ToolOutput
    {
        $state = ToolSchema::text($arguments, 'state');
        $state = null === $state ? null : (RequestState::tryFrom($state) ?? throw ToolRefusal::invalidArgument('The argument "state" is open or closed.'));
        try {
            $requests = $this->reads->list($state);
        } catch (PrivacyRefused $refused) {
            throw ToolRefusal::of($refused);
        }
        $count = \count($requests);

        return new ToolOutput(['items' => array_map(static fn (\Foresi\Privacy\Application\RequestView $view): array => PrivacyJson::request($view), $requests)], 1 === $count ? '1 request.' : \sprintf('%d requests.', $count));
    }
}
