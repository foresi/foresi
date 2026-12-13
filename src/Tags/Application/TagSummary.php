<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Tags\Application;

use Foresi\Tags\Domain\TagColour;

/**
 * A tag as Settings → Tags, REST and MCP show it: with how many records of
 * each kind carry it, and who trashed it and when.
 */
final readonly class TagSummary
{
    /**
     * @param array<string, int> $records by kind
     */
    public function __construct(
        public string $id,
        public string $name,
        public TagColour $colour,
        public array $records,
        public \DateTimeImmutable $createdAt,
        public ?\DateTimeImmutable $deletedAt,
        public ?string $deletedByName,
    ) {
    }

    public function total(): int
    {
        return array_sum($this->records);
    }

    public function isTrashed(): bool
    {
        return $this->deletedAt instanceof \DateTimeImmutable;
    }
}
