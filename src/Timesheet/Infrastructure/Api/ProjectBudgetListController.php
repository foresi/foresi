<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Timesheet\Infrastructure\Api;

use Foresi\Shared\Infrastructure\Operation\InvalidInput;
use OpenApi\Attributes as OA;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\Routing\Attribute\Route;

/**
 * GET /api/v1/project-budgets: the time budgets of the projects the token's
 * person sees, side by side, with what the hours left are worth for an owner
 * (ADR 0067).
 */
#[AsController]
final readonly class ProjectBudgetListController
{
    /** The route the cash-flow items of remaining budgets name as their place in the API. */
    public const string ROUTE = 'api_v1_project_budgets';

    public function __construct(private ProjectBudgetListApi $api)
    {
    }

    #[Route('/api/v1/project-budgets', name: self::ROUTE, methods: ['GET'])]
    #[OA\Tag(name: 'Projects')]
    #[OA\Parameter(name: 'client_id', description: 'Only the budgets of this client\'s projects.', in: 'query', required: false, schema: new OA\Schema(type: 'string', format: 'uuid'))]
    #[OA\Parameter(name: 'project_id', description: 'Only the budget of this project.', in: 'query', required: false, schema: new OA\Schema(type: 'string', format: 'uuid'))]
    #[OA\Parameter(name: 'archived', description: 'true lists the budgets of archived projects too; they are left out by default.', in: 'query', required: false, schema: new OA\Schema(type: 'boolean', default: false))]
    #[OA\Parameter(name: 'over', description: 'true lists only the projects over budget.', in: 'query', required: false, schema: new OA\Schema(type: 'boolean', default: false))]
    #[OA\Response(response: 200, description: 'The projects with a time budget, by name: the project and its client, whether it is archived, counting (all or billable: which time uses the budget), the budget, the time used and what is left in hours and minutes (left is negative over budget), used_percent and over_budget; for an owner whose token has hourly_rates:read also rate (the project\'s hourly rate invoicing would take for hours nobody logged yet: its hourly deal line, its own or its client\'s; null without one) and left_amount (the hours left, rounded to a hundredth, at the rate; zero over budget; null without a rate). total sums the hours, and for an owner left_amounts per currency, never converted. Logged time leaves the budget at once and is unbilled time (GET /api/v1/time-entries/unbilled).', content: new OA\JsonContent(properties: [new OA\Property(property: 'data', type: 'object')], type: 'object'))]
    #[OA\Response(response: 400, description: 'A parameter cannot be read (invalid_parameter).', content: new OA\JsonContent(ref: '#/components/schemas/Problem'))]
    #[OA\Response(response: 401, description: 'No valid token.', content: new OA\JsonContent(ref: '#/components/schemas/Problem'))]
    #[OA\Response(response: 403, description: 'The token lacks the projects:read scope.', content: new OA\JsonContent(ref: '#/components/schemas/Problem'))]
    #[OA\Response(response: 429, description: 'The token made too many requests.', content: new OA\JsonContent(ref: '#/components/schemas/Problem'))]
    public function list(Request $request): JsonResponse
    {
        $text = static fn (string $name): ?string => '' === trim($request->query->getString($name)) ? null : trim($request->query->getString($name));
        $flag = static function (string $name) use ($text): bool {
            $value = $text($name);
            if (null === $value) {
                return false;
            }
            if (!\in_array($value, ['true', 'false', '1', '0'], true)) {
                throw new InvalidInput($name, 'must be true or false.');
            }

            return \in_array($value, ['true', '1'], true);
        };

        return new JsonResponse(['data' => $this->api->of($text('client_id'), $text('project_id'), $flag('archived'), $flag('over'))]);
    }
}
