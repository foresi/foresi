<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Invoicing\Infrastructure\Api;

use Foresi\Invoicing\Application\Api\SendWrites;
use Foresi\Shared\Application\Api\ScopeGuard;
use OpenApi\Attributes as OA;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\Routing\Attribute\Route;

/**
 * The sends of a sales document, read with the invoice_sends:read scope by the
 * owners and members of the organisation: invoices:read does not show whom the
 * firm e-mails.
 */
#[AsController]
final readonly class InvoiceSendApiController
{
    public const string READ_SCOPE = 'invoice_sends:read';
    public const string LIST = 'api_v1_invoice_sends';

    public function __construct(private ScopeGuard $scope, private SendWrites $writes)
    {
    }

    #[Route('/api/v1/invoices/{invoiceId}/sends', name: self::LIST, methods: ['GET'])]
    #[OA\Tag(name: 'Invoices')]
    #[OA\Response(response: 200, description: 'The sends of the document, oldest first: e-mails of the document and reminders, with where each stands.', content: new OA\JsonContent(properties: [new OA\Property(property: 'data', type: 'array', items: new OA\Items(ref: '#/components/schemas/InvoiceSend'))], type: 'object'))]
    #[OA\Response(response: 400, description: 'The id is not a UUID (invalid_parameter).', content: new OA\JsonContent(ref: '#/components/schemas/Problem'))]
    #[OA\Response(response: 401, description: 'No valid token.', content: new OA\JsonContent(ref: '#/components/schemas/Problem'))]
    #[OA\Response(response: 403, description: 'The token lacks the invoice_sends:read scope (insufficient_scope), or its person is a guest (forbidden).', content: new OA\JsonContent(ref: '#/components/schemas/Problem'))]
    #[OA\Response(response: 404, description: 'The organisation has no such document.', content: new OA\JsonContent(ref: '#/components/schemas/Problem'))]
    #[OA\Response(response: 429, description: 'The token made too many requests.', content: new OA\JsonContent(ref: '#/components/schemas/Problem'))]
    public function list(string $invoiceId): JsonResponse
    {
        $this->scope->require(self::READ_SCOPE);

        return new JsonResponse(['data' => array_map(InvoiceSendJson::send(...), $this->writes->sends($invoiceId))]);
    }
}
