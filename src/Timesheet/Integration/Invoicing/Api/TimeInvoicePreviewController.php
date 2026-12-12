<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Timesheet\Integration\Invoicing\Api;

use Foresi\Shared\Infrastructure\Operation\InvalidInput;
use OpenApi\Attributes as OA;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\Routing\Attribute\Route;

/**
 * What POST /api/v1/time-entries/invoice would bill with the same fields,
 * writing nothing; it shows rates, so it needs hourly_rates:read as well.
 */
#[AsController]
final readonly class TimeInvoicePreviewController
{
    public const string PREVIEW = 'api_v1_time_invoice_preview';

    public function __construct(private TimeInvoicePreviews $previews)
    {
    }

    #[Route('/api/v1/time-entries/invoice-preview', name: self::PREVIEW, methods: ['POST'], priority: 1)]
    #[OA\Tag(name: 'Time')]
    #[OA\RequestBody(description: 'The fields of POST /api/v1/time-entries/invoice; the header fields are ignored.', content: new OA\JsonContent(type: 'object'))]
    #[OA\Response(response: 200, description: 'The lines the time makes, with their hours, rates, amounts and entries, the total without VAT and expected_total to send with the invoice; left_out lists the timers that still run. Nothing is written.', content: new OA\JsonContent(properties: [new OA\Property(property: 'data', ref: '#/components/schemas/TimeInvoicePreview')], type: 'object'))]
    #[OA\Response(response: 400, description: 'A field cannot be read (invalid_parameter), or names projects or entries outside the customer\'s time.', content: new OA\JsonContent(ref: '#/components/schemas/Problem'))]
    #[OA\Response(response: 401, description: 'No valid token.', content: new OA\JsonContent(ref: '#/components/schemas/Problem'))]
    #[OA\Response(response: 403, description: 'The token lacks invoices:read, time_entries:read or hourly_rates:read (insufficient_scope), or its person is not an owner (owner_only).', content: new OA\JsonContent(ref: '#/components/schemas/Problem'))]
    #[OA\Response(response: 409, description: 'Nothing is left to invoice (nothing), time has no rate (rate_missing, with project_ids, person_ids and missing), the rates are in other currencies (currencies, firm_currency), or the time makes too many lines (too_many_lines).', content: new OA\JsonContent(ref: '#/components/schemas/Problem'))]
    #[OA\Response(response: 429, description: 'The token made too many requests.', content: new OA\JsonContent(ref: '#/components/schemas/Problem'))]
    public function preview(Request $request): JsonResponse
    {
        try {
            $sent = '' === $request->getContent() ? [] : json_decode($request->getContent(), true, 64, \JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            throw new InvalidInput('body', 'must be a JSON object.');
        }
        if (!\is_array($sent) || (array_is_list($sent) && [] !== $sent)) {
            throw new InvalidInput('body', 'must be a JSON object.');
        }

        return new JsonResponse(['data' => $this->previews->of($sent)]);
    }
}
