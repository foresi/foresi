<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Import\Application\Target;

use Foresi\Import\Contract\ImportTarget;
use Foresi\Import\Contract\ImportTargets;

/**
 * All import targets, found by their key. A target whose records take custom
 * fields comes extended with them (TargetExtension).
 */
final class TargetRegistry implements ImportTargets
{
    /** @var array<string, ImportTarget> */
    private array $targets = [];

    /**
     * @param iterable<ImportTarget> $targets
     */
    public function __construct(
        iterable $targets,
        ?TargetExtension $extension = null,
    ) {
        foreach ($targets as $target) {
            $target = $extension?->extend($target) ?? $target;
            $this->targets[$target->key()] = $target;
        }
    }

    public function get(string $key): ImportTarget
    {
        return $this->targets[$key] ?? throw new \InvalidArgumentException(\sprintf('Unknown import target "%s".', $key));
    }

    /**
     * @return list<ImportTarget>
     */
    public function all(): array
    {
        return array_values($this->targets);
    }
}
