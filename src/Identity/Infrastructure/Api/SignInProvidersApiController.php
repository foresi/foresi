<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Identity\Infrastructure\Api;

use Foresi\Identity\Application\Provider\ManageSignInProviders;
use Foresi\Identity\Application\Provider\ProviderRefused;
use Foresi\Shared\Application\Api\ScopeGuard;
use OpenApi\Attributes as OA;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\Routing\Attribute\Route;

/**
 * The sign-in providers of the instance (ADR 0060), read by the owner's personal
 * API token with the people:read scope. Turning one on or off is an operation
 * (EnableSignInProviderInput, DisableSignInProviderInput); adding, changing and
 * removing one stay on the screens, as they take a client secret.
 */
#[AsController]
final readonly class SignInProvidersApiController
{
    public const string LIST = 'api_v1_sign_in_providers';

    public function __construct(private ScopeGuard $scope, private ManageSignInProviders $providers)
    {
    }

    #[Route('/api/v1/sign-in-providers', name: self::LIST, methods: ['GET'])]
    #[OA\Tag(name: 'Identity')]
    #[OA\Response(response: 200, description: 'The sign-in providers, in the order they were added.', content: new OA\JsonContent(properties: [new OA\Property(property: 'data', type: 'array', items: new OA\Items(ref: '#/components/schemas/SignInProvider'))], type: 'object'))]
    #[OA\Response(response: 401, description: 'No valid token.', content: new OA\JsonContent(ref: '#/components/schemas/Problem'))]
    #[OA\Response(response: 403, description: 'The token lacks the people:read scope, or its person is not the owner of the organisation.', content: new OA\JsonContent(ref: '#/components/schemas/Problem'))]
    #[OA\Response(response: 429, description: 'The token made too many requests.', content: new OA\JsonContent(ref: '#/components/schemas/Problem'))]
    public function list(): JsonResponse
    {
        $this->scope->require(InvitationsApiController::READ_SCOPE);
        try {
            $providers = $this->providers->all();
        } catch (ProviderRefused $refused) {
            throw new AccessDeniedHttpException($refused->getMessage(), $refused);
        }

        return new JsonResponse(['data' => array_map(SignInProviderJson::of(...), $providers)]);
    }
}
