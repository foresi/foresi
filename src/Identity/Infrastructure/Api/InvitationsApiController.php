<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Identity\Infrastructure\Api;

use Foresi\Identity\Application\InvitationRefused;
use Foresi\Identity\Application\ManageInvitations;
use Foresi\Identity\Domain\Invitation;
use Foresi\Shared\Application\Api\ScopeGuard;
use OpenApi\Attributes as OA;
use Psr\Clock\ClockInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\Routing\Attribute\Route;

/**
 * The pending invitations of the organisation, read by the owner's personal API
 * token with the people:read scope. Inviting, sending again and revoking are
 * operations (InvitePersonInput and the others).
 */
#[AsController]
final readonly class InvitationsApiController
{
    public const string LIST = 'api_v1_invitations';
    /** The scope of the people of the organisation, which Identity declares. */
    public const string READ_SCOPE = 'people:read';

    public function __construct(private ScopeGuard $scope, private ManageInvitations $invitations, private ClockInterface $clock)
    {
    }

    #[Route('/api/v1/invitations', name: self::LIST, methods: ['GET'])]
    #[OA\Tag(name: 'Identity')]
    #[OA\Response(response: 200, description: 'The pending invitations, the one that expires first first.', content: new OA\JsonContent(properties: [new OA\Property(property: 'data', type: 'array', items: new OA\Items(ref: '#/components/schemas/Invitation'))], type: 'object'))]
    #[OA\Response(response: 401, description: 'No valid token.', content: new OA\JsonContent(ref: '#/components/schemas/Problem'))]
    #[OA\Response(response: 403, description: 'The token lacks the people:read scope, or its person is not the owner of the organisation.', content: new OA\JsonContent(ref: '#/components/schemas/Problem'))]
    #[OA\Response(response: 429, description: 'The token made too many requests.', content: new OA\JsonContent(ref: '#/components/schemas/Problem'))]
    public function list(): JsonResponse
    {
        $this->scope->require(self::READ_SCOPE);
        try {
            $pending = $this->invitations->pending();
        } catch (InvitationRefused $refused) {
            throw new AccessDeniedHttpException($refused->getMessage(), $refused);
        }
        $now = $this->clock->now();

        return new JsonResponse(['data' => array_map(static fn (Invitation $invitation): array => InvitationJson::of($invitation, $now), $pending)]);
    }
}
