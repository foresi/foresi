<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Party\Infrastructure\Api;

use Foresi\Party\Application\NoFirmYet;
use Foresi\Party\Application\Query\FirmBankAccountList;
use Foresi\Party\Application\UnknownFirmBankAccount;
use Foresi\Shared\Application\Api\ScopeGuard;
use OpenApi\Attributes as OA;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;

/**
 * The firm's bank accounts, for its owner. REST only, as their writes: where
 * customers pay is not an agent's to read or change (ADR 0032).
 */
#[AsController]
final readonly class FirmBankAccountApiController
{
    public const string PATH = '/api/v1/firm/bank-accounts';
    public const string LIST = 'api_v1_firm_bank_accounts';
    public const string SHOW = 'api_v1_firm_bank_account';
    /** The scope of the firm's bank accounts, which Party declares. */
    public const string READ_SCOPE = 'firm_bank_accounts:read';

    public function __construct(private ScopeGuard $scope, private FirmBankAccountList $accounts)
    {
    }

    #[Route(self::PATH, name: self::LIST, methods: ['GET'])]
    #[OA\Tag(name: 'Contacts')]
    #[OA\Response(response: 200, description: 'The bank accounts of the firm, where its customers pay: the primary one first, then in the order of the bank settings page, the archived ones included.', content: new OA\JsonContent(properties: [new OA\Property(property: 'data', type: 'array', items: new OA\Items(ref: '#/components/schemas/FirmBankAccount'))], type: 'object'))]
    #[OA\Response(response: 401, description: 'No valid token.', content: new OA\JsonContent(ref: '#/components/schemas/Problem'))]
    #[OA\Response(response: 403, description: 'The token lacks the firm_bank_accounts:read scope (insufficient_scope), or its person is not the owner (owner_only).', content: new OA\JsonContent(ref: '#/components/schemas/Problem'))]
    #[OA\Response(response: 404, description: 'The instance has no firm yet: its first-run setup has not happened.', content: new OA\JsonContent(ref: '#/components/schemas/Problem'))]
    #[OA\Response(response: 429, description: 'The token made too many requests.', content: new OA\JsonContent(ref: '#/components/schemas/Problem'))]
    public function list(): JsonResponse
    {
        $this->scope->require(self::READ_SCOPE);
        try {
            $accounts = $this->accounts->all();
        } catch (NoFirmYet $none) {
            throw new NotFoundHttpException('The instance has no firm yet.', $none);
        }

        return new JsonResponse(['data' => array_map(FirmBankAccountJson::detail(...), $accounts)]);
    }

    #[Route(self::PATH.'/{accountId}', name: self::SHOW, methods: ['GET'])]
    #[OA\Tag(name: 'Contacts')]
    #[OA\Response(response: 200, description: 'A bank account of the firm.', content: new OA\JsonContent(properties: [new OA\Property(property: 'data', ref: '#/components/schemas/FirmBankAccount')], type: 'object'))]
    #[OA\Response(response: 401, description: 'No valid token.', content: new OA\JsonContent(ref: '#/components/schemas/Problem'))]
    #[OA\Response(response: 403, description: 'The token lacks the firm_bank_accounts:read scope (insufficient_scope), or its person is not the owner (owner_only).', content: new OA\JsonContent(ref: '#/components/schemas/Problem'))]
    #[OA\Response(response: 404, description: 'The firm has no such account.', content: new OA\JsonContent(ref: '#/components/schemas/Problem'))]
    #[OA\Response(response: 429, description: 'The token made too many requests.', content: new OA\JsonContent(ref: '#/components/schemas/Problem'))]
    public function show(string $accountId): JsonResponse
    {
        $this->scope->require(self::READ_SCOPE);
        try {
            $account = $this->accounts->one($accountId);
        } catch (UnknownFirmBankAccount $unknown) {
            throw new NotFoundHttpException('The firm has no such bank account.', $unknown);
        }

        return new JsonResponse(['data' => FirmBankAccountJson::detail($account)]);
    }
}
