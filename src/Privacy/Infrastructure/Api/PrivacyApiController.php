<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Privacy\Infrastructure\Api;

use Foresi\Privacy\Application\Erasure\Erasures;
use Foresi\Privacy\Application\Export\ExportStore;
use Foresi\Privacy\Application\PrivacyRefused;
use Foresi\Privacy\Application\RequestReads;
use Foresi\Privacy\Application\RequestView;
use Foresi\Privacy\Domain\ExportState;
use Foresi\Privacy\Domain\RequestState;
use Foresi\Shared\Application\Api\ScopeGuard;
use OpenApi\Attributes as OA;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\ResponseHeaderBag;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Routing\Requirement\Requirement;

/**
 * The requests of people about their data read by a personal API token with
 * the privacy:read scope, for the owners, and their exports downloaded; what
 * the use cases refuse is answered by the shared refusal contract (ADR 0032).
 */
#[AsController]
final readonly class PrivacyApiController
{
    public const string READ_SCOPE = 'privacy:read';
    public const string REQUESTS = 'api_v1_privacy_requests';
    public const string REQUEST = 'api_v1_privacy_request';
    public const string EXPORT = 'api_v1_privacy_request_export';
    public const string ERASURE = 'api_v1_privacy_request_erasure';

    public function __construct(private ScopeGuard $scope, private RequestReads $reads, private Erasures $erasures, private ExportStore $store, private UrlGeneratorInterface $urls)
    {
    }

    #[Route('/api/v1/privacy/requests', name: self::REQUESTS, methods: ['GET'])]
    #[OA\Tag(name: 'Privacy')]
    #[OA\Parameter(name: 'state', description: 'open lists the open requests by due day, closed the closed ones, the last closed first; left out, all by due day.', in: 'query', schema: new OA\Schema(type: 'string', enum: ['open', 'closed']))]
    #[OA\Response(response: 200, description: 'The requests of people about their data.', content: new OA\JsonContent(properties: [new OA\Property(property: 'data', type: 'array', items: new OA\Items(ref: '#/components/schemas/PrivacyRequest'))], type: 'object'))]
    #[OA\Response(response: 400, description: 'An unknown state.', content: new OA\JsonContent(ref: '#/components/schemas/Problem'))]
    #[OA\Response(response: 401, description: 'No valid token.', content: new OA\JsonContent(ref: '#/components/schemas/Problem'))]
    #[OA\Response(response: 403, description: 'The token lacks the privacy:read scope, or its person is no owner.', content: new OA\JsonContent(ref: '#/components/schemas/Problem'))]
    public function requests(Request $request): JsonResponse
    {
        $this->scope->require(self::READ_SCOPE);
        $state = $request->query->getString('state');
        $state = '' === $state ? null : (RequestState::tryFrom($state) ?? throw PrivacyRefused::invalid('state_unknown', 'state', 'The state is open or closed.'));

        return new JsonResponse(['data' => array_map($this->json(...), $this->reads->list($state))]);
    }

    #[Route('/api/v1/privacy/requests/{requestId}', name: self::REQUEST, requirements: ['requestId' => Requirement::UUID], methods: ['GET'])]
    #[OA\Tag(name: 'Privacy')]
    #[OA\Response(response: 200, description: 'The request, with what each module keeps about the person (found).', content: new OA\JsonContent(properties: [new OA\Property(property: 'data', ref: '#/components/schemas/PrivacyRequest')], type: 'object'))]
    #[OA\Response(response: 401, description: 'No valid token.', content: new OA\JsonContent(ref: '#/components/schemas/Problem'))]
    #[OA\Response(response: 403, description: 'The token lacks the privacy:read scope, or its person is no owner.', content: new OA\JsonContent(ref: '#/components/schemas/Problem'))]
    #[OA\Response(response: 404, description: 'There is no request with this id.', content: new OA\JsonContent(ref: '#/components/schemas/Problem'))]
    public function request(string $requestId): JsonResponse
    {
        $this->scope->require(self::READ_SCOPE);

        return new JsonResponse(['data' => $this->json($this->reads->one($requestId, true))]);
    }

    #[Route('/api/v1/privacy/requests/{requestId}/erasure', name: self::ERASURE, requirements: ['requestId' => Requirement::UUID], methods: ['GET'])]
    #[OA\Tag(name: 'Privacy')]
    #[OA\Response(response: 200, description: 'What erasing the person does, rehearsed and rolled back so nothing changes; once erased, what it did.', content: new OA\JsonContent(properties: [new OA\Property(property: 'data', ref: '#/components/schemas/PrivacyErasure')], type: 'object'))]
    #[OA\Response(response: 401, description: 'No valid token.', content: new OA\JsonContent(ref: '#/components/schemas/Problem'))]
    #[OA\Response(response: 403, description: 'The token lacks the privacy:read scope, or its person is no owner.', content: new OA\JsonContent(ref: '#/components/schemas/Problem'))]
    #[OA\Response(response: 404, description: 'There is no request with this id.', content: new OA\JsonContent(ref: '#/components/schemas/Problem'))]
    #[OA\Response(response: 409, description: 'The request is closed, or it is no request for erasure.', content: new OA\JsonContent(ref: '#/components/schemas/Problem'))]
    public function erasure(string $requestId): JsonResponse
    {
        $this->scope->require(self::READ_SCOPE);

        return new JsonResponse(['data' => PrivacyJson::erasure($this->erasures->plan($requestId))]);
    }

    #[Route('/api/v1/privacy/requests/{requestId}/export', name: self::EXPORT, requirements: ['requestId' => Requirement::UUID], methods: ['GET'])]
    #[OA\Tag(name: 'Privacy')]
    #[OA\Response(response: 200, description: 'The export, a ZIP: data.json, README.html and the files.', content: new OA\MediaType(mediaType: 'application/zip', schema: new OA\Schema(type: 'string', format: 'binary')))]
    #[OA\Response(response: 401, description: 'No valid token.', content: new OA\JsonContent(ref: '#/components/schemas/Problem'))]
    #[OA\Response(response: 403, description: 'The token lacks the privacy:read scope, or its person is no owner.', content: new OA\JsonContent(ref: '#/components/schemas/Problem'))]
    #[OA\Response(response: 404, description: 'There is no request with this id, or its export is not ready.', content: new OA\JsonContent(ref: '#/components/schemas/Problem'))]
    public function export(string $requestId): BinaryFileResponse
    {
        $this->scope->require(self::READ_SCOPE);
        $request = $this->reads->request($requestId);
        $key = $request->exportFileKey();
        $path = ExportState::Ready === $request->exportState() && null !== $key ? $this->store->path($key) : null;
        if (null === $path) {
            throw PrivacyRefused::exportNotReady();
        }

        return self::download($path, $request->id(), $request->receivedOn());
    }

    /**
     * The ZIP as a download, named after the day the request was received.
     */
    public static function download(string $path, string $requestId, \DateTimeImmutable $receivedOn): BinaryFileResponse
    {
        $response = new BinaryFileResponse($path, headers: ['Content-Type' => 'application/zip', 'Cache-Control' => 'private, no-store'], autoEtag: false, autoLastModified: false);
        $response->setContentDisposition(ResponseHeaderBag::DISPOSITION_ATTACHMENT, \sprintf('personal-data-%s-%s.zip', $receivedOn->format('Y-m-d'), substr($requestId, -12)));

        return $response;
    }

    /**
     * @return array<string, mixed>
     */
    private function json(RequestView $view): array
    {
        return PrivacyJson::request($view, $this->urls->generate(self::EXPORT, ['requestId' => $view->request->id()]));
    }
}
