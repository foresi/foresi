<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Timesheet\Integration\Invoicing\Api;

use OpenApi\Attributes as OA;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\Routing\Attribute\Route;

/**
 * GET /api/v1/time-entries/unbilled: the time waiting to be invoiced, by
 * project, with what it is worth at the rates invoicing would take now (ADR 0057).
 */
#[AsController]
final readonly class UnbilledTimeController
{
    /** The route the cash-flow items of unbilled time name as their place in the API. */
    public const string ROUTE = 'api_v1_time_entries_unbilled';

    public function __construct(private UnbilledTimeApi $api)
    {
    }

    #[Route('/api/v1/time-entries/unbilled', name: self::ROUTE, methods: ['GET'], priority: 1)]
    #[OA\Tag(name: 'Time')]
    #[OA\Parameter(name: 'client_id', description: 'Only the time of this client\'s projects.', in: 'query', required: false, schema: new OA\Schema(type: 'string', format: 'uuid'))]
    #[OA\Parameter(name: 'project_id', description: 'Only the time of this project.', in: 'query', required: false, schema: new OA\Schema(type: 'string', format: 'uuid'))]
    #[OA\Parameter(name: 'until', description: 'Only the time worked on or before this day, YYYY-MM-DD, such as the last day of last month.', in: 'query', required: false, schema: new OA\Schema(type: 'string', format: 'date'))]
    #[OA\Response(response: 200, description: 'The billable time not invoiced yet, finished and not in the trash, by project (by name): the project and its client, the days it was worked from and until, minutes, hours (rounded to a hundredth, as an invoice bills them), unrated_minutes (the time without a rate, worth nothing until a rate is set) and amounts, one per currency, at the rates invoicing would take now; and the total of them all. Amounts in different currencies are never added together.', content: new OA\JsonContent(properties: [new OA\Property(property: 'data', type: 'object')], type: 'object'))]
    #[OA\Response(response: 400, description: 'A parameter cannot be read (invalid_parameter).', content: new OA\JsonContent(ref: '#/components/schemas/Problem'))]
    #[OA\Response(response: 401, description: 'No valid token.', content: new OA\JsonContent(ref: '#/components/schemas/Problem'))]
    #[OA\Response(response: 403, description: 'The token lacks time_entries:read or hourly_rates:read (insufficient_scope), or its person is not an owner (owner_only).', content: new OA\JsonContent(ref: '#/components/schemas/Problem'))]
    #[OA\Response(response: 429, description: 'The token made too many requests.', content: new OA\JsonContent(ref: '#/components/schemas/Problem'))]
    public function list(Request $request): JsonResponse
    {
        $text = static fn (string $name): ?string => '' === trim($request->query->getString($name)) ? null : trim($request->query->getString($name));

        return new JsonResponse(['data' => $this->api->of($text('client_id'), $text('project_id'), $text('until'))]);
    }
}
