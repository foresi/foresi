<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Ui\Column;

use Foresi\Shared\Contract\View\ListRelationTarget;
use Foresi\Ui\Contract\RelationTarget;
use Symfony\Component\DependencyInjection\Attribute\AutowireIterator;

/**
 * The rows the screens' relation targets declare (RelationTarget), as list
 * relation targets.
 */
final readonly class RelationTargetRows implements ListRelationTarget
{
    /**
     * @param iterable<RelationTarget> $targets
     */
    public function __construct(
        #[AutowireIterator(RelationTarget::ROOT_TAG)]
        private iterable $targets = [],
    ) {
    }

    public function root(string $list): ?string
    {
        foreach ($this->targets as $target) {
            $root = $target->root($list);
            if (null !== $root) {
                return $root;
            }
        }

        return null;
    }
}
