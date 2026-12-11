<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Banking\Infrastructure\Api;

use Foresi\Banking\Application\MovementRow;
use Foresi\Banking\Application\Query\MovementReads;
use Foresi\Shared\Application\Api\ScopeGuard;
use Foresi\Shared\Infrastructure\Api\Cursor;
use OpenApi\Attributes as OA;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\HttpKernel\Attribute\MapQueryString;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Requirement\Requirement;

/**
 * The bank movements of the firm, read by a personal API token with the
 * bank:read scope, by the owners and the members alike. What MovementReads
 * refuses is answered by the shared refusal contract (ADR 0032).
 */
#[AsController]
final readonly class BankMovementApiController
{
    public const string READ_SCOPE = 'bank:read';
    public const string LIST = 'api_v1_bank_movements';
    public const string SHOW = 'api_v1_bank_movement';

    public function __construct(private ScopeGuard $scope, private MovementReads $reads)
    {
    }

    #[Route('/api/v1/bank/movements', name: self::LIST, methods: ['GET'])]
    #[OA\Tag(name: 'Bank')]
    #[OA\Response(response: 200, description: 'The bank movements, the latest recorded first, and the cursor of the next slice.', content: new OA\JsonContent(ref: '#/components/schemas/BankMovementPage'))]
    #[OA\Response(response: 400, description: 'A parameter cannot be used.', content: new OA\JsonContent(ref: '#/components/schemas/Problem'))]
    #[OA\Response(response: 401, description: 'No valid token.', content: new OA\JsonContent(ref: '#/components/schemas/Problem'))]
    #[OA\Response(response: 403, description: 'The token lacks the bank:read scope, or its person is a guest.', content: new OA\JsonContent(ref: '#/components/schemas/Problem'))]
    #[OA\Response(response: 429, description: 'The token made too many requests.', content: new OA\JsonContent(ref: '#/components/schemas/Problem'))]
    public function list(#[MapQueryString(validationFailedStatusCode: 400)] BankMovementListQuery $query = new BankMovementListQuery()): JsonResponse
    {
        $this->scope->require(self::READ_SCOPE);
        $slice = $this->reads->slice($query->filter(), Cursor::decode($query->cursor), $query->limit);

        return new JsonResponse(['data' => array_map(static fn (MovementRow $row): array => BankMovementJson::row($row), $slice->rows), 'next_cursor' => Cursor::next($slice->hasMore ? $slice->lastId() : null)]);
    }

    #[Route('/api/v1/bank/movements/{id}', name: self::SHOW, requirements: ['id' => Requirement::UUID], methods: ['GET'])]
    #[OA\Tag(name: 'Bank')]
    #[OA\Response(response: 200, description: 'The bank movement with the invoices its payment pays.', content: new OA\JsonContent(properties: [new OA\Property(property: 'data', ref: '#/components/schemas/BankMovement')], type: 'object'))]
    #[OA\Response(response: 401, description: 'No valid token.', content: new OA\JsonContent(ref: '#/components/schemas/Problem'))]
    #[OA\Response(response: 403, description: 'The token lacks the bank:read scope, or its person is a guest.', content: new OA\JsonContent(ref: '#/components/schemas/Problem'))]
    #[OA\Response(response: 404, description: 'The firm has no such bank movement.', content: new OA\JsonContent(ref: '#/components/schemas/Problem'))]
    #[OA\Response(response: 429, description: 'The token made too many requests.', content: new OA\JsonContent(ref: '#/components/schemas/Problem'))]
    public function show(string $id): JsonResponse
    {
        $this->scope->require(self::READ_SCOPE);

        return new JsonResponse(['data' => BankMovementJson::row($this->reads->row($id))]);
    }
}
