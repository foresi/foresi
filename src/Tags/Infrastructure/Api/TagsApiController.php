<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Tags\Infrastructure\Api;

use Foresi\Shared\Application\Api\ScopeGuard;
use Foresi\Tags\Application\TagReads;
use OpenApi\Attributes as OA;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Requirement\Requirement;

/**
 * The tags of the firm read by a personal API token with the tags:read scope,
 * for the staff; what the use cases refuse is answered by the shared refusal
 * contract (ADR 0032).
 */
#[AsController]
final readonly class TagsApiController
{
    public const string READ_SCOPE = 'tags:read';
    public const string TAGS = 'api_v1_tags';
    public const string TAG = 'api_v1_tag';

    public function __construct(private ScopeGuard $scope, private TagReads $reads)
    {
    }

    #[Route('/api/v1/tags', name: self::TAGS, methods: ['GET'])]
    #[OA\Tag(name: 'Tags')]
    #[OA\Parameter(name: 'trashed', description: 'true lists the tags in the trash instead, the last trashed first.', in: 'query', schema: new OA\Schema(type: 'boolean'))]
    #[OA\Response(response: 200, description: 'The tags of the firm by name, with how many records of each kind carry them.', content: new OA\JsonContent(properties: [new OA\Property(property: 'data', type: 'array', items: new OA\Items(ref: '#/components/schemas/Tag'))], type: 'object'))]
    #[OA\Response(response: 401, description: 'No valid token.', content: new OA\JsonContent(ref: '#/components/schemas/Problem'))]
    #[OA\Response(response: 403, description: 'The token lacks the tags:read scope, or belongs to a guest.', content: new OA\JsonContent(ref: '#/components/schemas/Problem'))]
    public function tags(Request $request): JsonResponse
    {
        $this->scope->require(self::READ_SCOPE);
        $trashed = \in_array($request->query->getString('trashed'), ['1', 'true'], true);

        return new JsonResponse(['data' => array_map(TagsJson::tag(...), $this->reads->list($trashed))]);
    }

    #[Route('/api/v1/tags/{tagId}', name: self::TAG, requirements: ['tagId' => Requirement::UUID], methods: ['GET'])]
    #[OA\Tag(name: 'Tags')]
    #[OA\Response(response: 200, description: 'The tag, also one in the trash.', content: new OA\JsonContent(properties: [new OA\Property(property: 'data', ref: '#/components/schemas/Tag')], type: 'object'))]
    #[OA\Response(response: 401, description: 'No valid token.', content: new OA\JsonContent(ref: '#/components/schemas/Problem'))]
    #[OA\Response(response: 403, description: 'The token lacks the tags:read scope, or belongs to a guest.', content: new OA\JsonContent(ref: '#/components/schemas/Problem'))]
    #[OA\Response(response: 404, description: 'There is no tag with this id.', content: new OA\JsonContent(ref: '#/components/schemas/Problem'))]
    public function tag(string $tagId): JsonResponse
    {
        $this->scope->require(self::READ_SCOPE);

        return new JsonResponse(['data' => TagsJson::tag($this->reads->one($tagId))]);
    }
}
