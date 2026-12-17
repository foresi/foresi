<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Tags\Infrastructure\Api\Operation;

use Foresi\Shared\Contract\Operation\OperationOutput;
use Foresi\Tags\Application\TagReads;
use Foresi\Tags\Domain\Tag;
use Foresi\Tags\Infrastructure\Api\TagsApiController;
use Foresi\Tags\Infrastructure\Api\TagsJson;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

/**
 * The answer of a write of Tags: the tag as GET /api/v1/tags/{id} reads it, a
 * summary and, for a new one, where it is read.
 */
final readonly class TagAnswer
{
    public function __construct(private TagReads $reads, private UrlGeneratorInterface $urls)
    {
    }

    public function of(Tag $tag, string $summary, bool $created = false): OperationOutput
    {
        return new OperationOutput(
            TagsJson::tag($this->reads->one($tag->id())),
            \sprintf($summary, $tag->name()),
            $created ? $this->urls->generate(TagsApiController::TAG, ['tagId' => $tag->id()]) : null,
        );
    }
}
