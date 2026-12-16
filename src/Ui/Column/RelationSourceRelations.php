<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Ui\Column;

use Foresi\Shared\Contract\View\ListRelation;
use Foresi\Shared\Contract\View\ListRelationSource;
use Foresi\Ui\Contract\RelationSource;
use Symfony\Component\DependencyInjection\Attribute\AutowireIterator;

/**
 * The relations the screens' relation sources declare (RelationSource), as list
 * relations, so a list's related fields come from one catalogue whichever contract a module
 * declares them in.
 */
final readonly class RelationSourceRelations implements ListRelationSource
{
    /**
     * @param iterable<RelationSource> $sources
     */
    public function __construct(
        #[AutowireIterator(RelationSource::TAG)]
        private iterable $sources = [],
    ) {
    }

    public function relations(string $list): iterable
    {
        foreach ($this->sources as $source) {
            foreach ($source->relations($list) as $relation) {
                yield new ListRelation($relation->key, $relation->label, $relation->within, $relation->target, $relation->on, $relation->name, $relation->nameLabel);
            }
        }
    }
}
