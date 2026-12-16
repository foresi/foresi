<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Timesheet\Infrastructure\Api;

use Foresi\Shared\Application\Api\ScopeGuard;
use Foresi\Timesheet\Application\ProjectTimeSettings;
use OpenApi\Attributes as OA;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\Routing\Attribute\Route;

/**
 * The project's own hourly rate, for an owner, with the hourly_rates scope:
 * projects:read does not reach prices.
 */
#[AsController]
final readonly class ProjectHourlyRateApiController
{
    public const string RATE = 'api_v1_project_hourly_rate';
    public const string READ_SCOPE = 'hourly_rates:read';

    public function __construct(private ScopeGuard $scope, private ProjectTimeSettings $settings)
    {
    }

    #[Route('/api/v1/projects/{projectId}/hourly-rate', name: self::RATE, methods: ['GET'])]
    #[OA\Tag(name: 'Projects')]
    #[OA\Response(response: 200, description: 'The project\'s own hourly rate, null for none; never the rates of its people or its client.', content: new OA\JsonContent(properties: [new OA\Property(property: 'data', ref: '#/components/schemas/ProjectHourlyRate')], type: 'object'))]
    #[OA\Response(response: 401, description: 'No valid token.', content: new OA\JsonContent(ref: '#/components/schemas/Problem'))]
    #[OA\Response(response: 403, description: 'The token lacks the hourly_rates:read scope (insufficient_scope), or its person is not an owner (owner_only).', content: new OA\JsonContent(ref: '#/components/schemas/Problem'))]
    #[OA\Response(response: 404, description: 'No such project.', content: new OA\JsonContent(ref: '#/components/schemas/Problem'))]
    #[OA\Response(response: 429, description: 'The token made too many requests.', content: new OA\JsonContent(ref: '#/components/schemas/Problem'))]
    public function rate(string $projectId): JsonResponse
    {
        $this->scope->require(self::READ_SCOPE);

        return new JsonResponse(['data' => TimesheetJson::hourlyRate($projectId, $this->settings->ownHourlyRate($projectId))]);
    }
}
