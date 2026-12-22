<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\CashFlow\Infrastructure\Api;

use Foresi\CashFlow\Application\CashFlowAccess;
use Foresi\CashFlow\Application\CashFlowRefused;
use Foresi\CashFlow\Application\Forecasts;
use Foresi\CashFlow\Application\PairingReads;
use Foresi\CashFlow\Application\PlannedItemReads;
use Foresi\CashFlow\Application\PlannedItemVatRule;
use Foresi\CashFlow\Application\Scenarios;
use Foresi\CashFlow\Domain\PlannedItem;
use Foresi\CashFlow\Infrastructure\Api\Operation\ScenarioAnswer;
use Foresi\Instance\Application\InstanceClock;
use Foresi\Shared\Application\Api\ScopeGuard;
use OpenApi\Attributes as OA;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\Routing\Attribute\Route;

/**
 * The cash flow read by a personal API token with the cashflow:read scope:
 * the forecast of the firm of the instance and its planned items. What the use cases refuse is
 * answered by the shared refusal contract (ADR 0032).
 */
#[AsController]
final readonly class CashFlowApiController
{
    public const string READ_SCOPE = 'cashflow:read';
    public const string FORECAST = 'api_v1_cash_flow_forecast';
    public const string PLANNED_ITEMS = 'api_v1_cash_flow_planned_items';
    public const string PLANNED_ITEM = 'api_v1_cash_flow_planned_item';
    public const string PAIRINGS = 'api_v1_cash_flow_pairings';
    public const string SCENARIOS = 'api_v1_cash_flow_scenarios';

    public function __construct(private ScopeGuard $scope, private Forecasts $forecasts, private PlannedItemReads $items, private InstanceClock $clock, private CashFlowAccess $access, private PlannedItemVatRule $vat, private PairingReads $pairings, private PairingAnswers $pairingAnswers, private Scenarios $scenarios, private ScenarioAnswer $scenarioAnswer)
    {
    }

    #[Route('/api/v1/cash-flow/forecast', name: self::FORECAST, methods: ['GET'])]
    #[OA\Tag(name: 'Cash flow')]
    #[OA\Parameter(name: 'from', description: 'The first day, today or later; today when left out.', in: 'query', schema: new OA\Schema(type: 'string', format: 'date'))]
    #[OA\Parameter(name: 'months', description: 'How many calendar months the forecast covers, 1 to 24; 12 when left out.', in: 'query', schema: new OA\Schema(type: 'integer'))]
    #[OA\Parameter(name: 'weeks_until', description: 'Weeks are used up to the week that holds this day, then months; the end of next month when left out.', in: 'query', schema: new OA\Schema(type: 'string', format: 'date'))]
    #[OA\Parameter(name: 'certainty', description: 'The certainties counted, separated by commas: document, work, schedule, deal, budget, plan, estimate; all when left out. The balances, lowest and shortfall_on are then those of the chosen flows; the balance today is never filtered.', in: 'query', schema: new OA\Schema(type: 'string', example: 'document,schedule'))]
    #[OA\Parameter(name: 'scenario', description: 'The id of the scenario whose planned items count; the main one when left out.', in: 'query', schema: new OA\Schema(type: 'string', format: 'uuid'))]
    #[OA\Parameter(name: 'compare', description: 'The ids of other scenarios, separated by commas, whose closing balances, lowest point and shortfall are answered in comparisons next to the forecast.', in: 'query', schema: new OA\Schema(type: 'string'))]
    #[OA\Response(response: 200, description: 'The forecast of the firm in CZK.', content: new OA\JsonContent(properties: [new OA\Property(property: 'data', ref: '#/components/schemas/CashFlowForecast')], type: 'object'))]
    #[OA\Response(response: 400, description: 'A parameter cannot be used.', content: new OA\JsonContent(ref: '#/components/schemas/Problem'))]
    #[OA\Response(response: 401, description: 'No valid token.', content: new OA\JsonContent(ref: '#/components/schemas/Problem'))]
    #[OA\Response(response: 403, description: 'The token lacks the cashflow:read scope.', content: new OA\JsonContent(ref: '#/components/schemas/Problem'))]
    #[OA\Response(response: 404, description: 'The instance has no firm yet.', content: new OA\JsonContent(ref: '#/components/schemas/Problem'))]
    public function forecast(Request $request): JsonResponse
    {
        $this->scope->require(self::READ_SCOPE);
        $query = $request->query;
        $months = $query->getString('months');
        if ('' !== $months && 1 !== preg_match('/^[0-9]{1,3}\z/', $months)) {
            throw CashFlowRefused::invalid('months_invalid', 'months', 'months is a whole number of months, 1 to 24.');
        }
        $certainty = $this->optional($request, 'certainty');
        $certainties = null === $certainty ? null : Forecasts::certainties(explode(',', $certainty));
        $compare = $this->optional($request, 'compare');
        $forecast = $this->forecasts->of($this->optional($request, 'from'), '' === $months ? null : (int) $months, $this->optional($request, 'weeks_until'), $certainties, scenario: $this->optional($request, 'scenario'), compare: null === $compare ? [] : array_values(array_filter(array_map(trim(...), explode(',', $compare)), static fn (string $id): bool => '' !== $id)));

        return new JsonResponse(['data' => CashFlowJson::forecast($forecast, $this->access->firm())]);
    }

    #[Route('/api/v1/cash-flow/planned-items', name: self::PLANNED_ITEMS, methods: ['GET'])]
    #[OA\Tag(name: 'Cash flow')]
    #[OA\Response(response: 200, description: 'The planned items of the firm, oldest first.', content: new OA\JsonContent(properties: [new OA\Property(property: 'data', type: 'array', items: new OA\Items(ref: '#/components/schemas/CashFlowPlannedItem'))], type: 'object'))]
    #[OA\Response(response: 400, description: 'A parameter cannot be used.', content: new OA\JsonContent(ref: '#/components/schemas/Problem'))]
    #[OA\Response(response: 401, description: 'No valid token.', content: new OA\JsonContent(ref: '#/components/schemas/Problem'))]
    #[OA\Response(response: 403, description: 'The token lacks the cashflow:read scope.', content: new OA\JsonContent(ref: '#/components/schemas/Problem'))]
    #[OA\Response(response: 404, description: 'The instance has no firm yet.', content: new OA\JsonContent(ref: '#/components/schemas/Problem'))]
    public function plannedItems(): JsonResponse
    {
        $this->scope->require(self::READ_SCOPE);
        $zone = $this->clock->timezone();
        $items = $this->items->all();
        $firm = $this->access->firm();

        return new JsonResponse(['data' => array_map(fn (PlannedItem $item): array => CashFlowJson::plannedItem($item, $zone, $firm, $this->vat->isMissing($item)), $items)]);
    }

    #[Route('/api/v1/cash-flow/planned-items/{plannedItemId}', name: self::PLANNED_ITEM, methods: ['GET'])]
    #[OA\Tag(name: 'Cash flow')]
    #[OA\Response(response: 200, description: 'The planned item.', content: new OA\JsonContent(properties: [new OA\Property(property: 'data', ref: '#/components/schemas/CashFlowPlannedItem')], type: 'object'))]
    #[OA\Response(response: 401, description: 'No valid token.', content: new OA\JsonContent(ref: '#/components/schemas/Problem'))]
    #[OA\Response(response: 403, description: 'The token lacks the cashflow:read scope.', content: new OA\JsonContent(ref: '#/components/schemas/Problem'))]
    #[OA\Response(response: 404, description: 'The organisation has no such planned item.', content: new OA\JsonContent(ref: '#/components/schemas/Problem'))]
    public function plannedItem(string $plannedItemId): JsonResponse
    {
        $this->scope->require(self::READ_SCOPE);

        $item = $this->items->one($plannedItemId);

        return new JsonResponse(['data' => CashFlowJson::plannedItem($item, $this->clock->timezone(), $this->access->firm(), $this->vat->isMissing($item))]);
    }

    #[Route('/api/v1/cash-flow/scenarios', name: self::SCENARIOS, methods: ['GET'])]
    #[OA\Tag(name: 'Cash flow')]
    #[OA\Response(response: 200, description: 'The scenarios of the plan in their order, the main one among them.', content: new OA\JsonContent(properties: [new OA\Property(property: 'data', type: 'array', items: new OA\Items(ref: '#/components/schemas/CashFlowScenario'))], type: 'object'))]
    #[OA\Response(response: 401, description: 'No valid token.', content: new OA\JsonContent(ref: '#/components/schemas/Problem'))]
    #[OA\Response(response: 403, description: 'The token lacks the cashflow:read scope.', content: new OA\JsonContent(ref: '#/components/schemas/Problem'))]
    public function scenarios(): JsonResponse
    {
        $this->scope->require(self::READ_SCOPE);

        return new JsonResponse(['data' => array_map($this->scenarioAnswer->row(...), $this->scenarios->all())]);
    }

    #[Route('/api/v1/cash-flow/pairings', name: self::PAIRINGS, methods: ['GET'])]
    #[OA\Tag(name: 'Cash flow')]
    #[OA\Parameter(name: 'state', description: 'Only the pairings in this state: auto, confirmed, proposed or declined.', in: 'query', schema: new OA\Schema(type: 'string', enum: ['auto', 'confirmed', 'proposed', 'declined']))]
    #[OA\Parameter(name: 'planned_item_id', description: 'Only the pairings paired or proposed with this planned item.', in: 'query', schema: new OA\Schema(type: 'string', format: 'uuid'))]
    #[OA\Response(response: 200, description: 'The pairings of documents with planned occurrences, oldest first.', content: new OA\JsonContent(properties: [new OA\Property(property: 'data', type: 'array', items: new OA\Items(ref: '#/components/schemas/CashFlowPairing'))], type: 'object'))]
    #[OA\Response(response: 400, description: 'A parameter cannot be used.', content: new OA\JsonContent(ref: '#/components/schemas/Problem'))]
    #[OA\Response(response: 401, description: 'No valid token.', content: new OA\JsonContent(ref: '#/components/schemas/Problem'))]
    #[OA\Response(response: 403, description: 'The token lacks the cashflow:read scope.', content: new OA\JsonContent(ref: '#/components/schemas/Problem'))]
    public function pairings(Request $request): JsonResponse
    {
        $this->scope->require(self::READ_SCOPE);

        return new JsonResponse(['data' => $this->pairingAnswers->rows($this->pairings->list($this->optional($request, 'state'), $this->optional($request, 'planned_item_id')))]);
    }

    private function optional(Request $request, string $name): ?string
    {
        $value = trim($request->query->getString($name));

        return '' === $value ? null : $value;
    }
}
