<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Tags\Infrastructure\Api;

use Foresi\Tags\Application\TagSummary;

/**
 * A tag as REST and MCP answer it, the schema Tag of config/api/schemas.yaml.
 */
final class TagsJson
{
    /**
     * @return array<string, mixed>
     */
    public static function tag(TagSummary $tag): array
    {
        $records = [];
        foreach ($tag->records as $kind => $count) {
            $records[] = ['kind' => $kind, 'count' => $count];
        }

        return [
            'id' => $tag->id,
            'name' => $tag->name,
            'colour' => $tag->colour->value,
            'records' => $records,
            'record_count' => $tag->total(),
            'trashed' => $tag->isTrashed(),
            'deleted_at' => $tag->deletedAt?->format(\DATE_ATOM),
            'created_at' => $tag->createdAt->format(\DATE_ATOM),
        ];
    }
}
