<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Tags\Integration\Ui\Column;

use Foresi\Tags\Contract\TaggedList;
use Foresi\Tags\Contract\TaggedLists;
use Foresi\Tags\Contract\Tags;
use Foresi\Ui\Contract\Relation;
use Foresi\Ui\Contract\RelationSource;
use Symfony\Component\DependencyInjection\Attribute\AutowireIterator;

/**
 * The filter of a list by its rows' tags (Ui's to-many relation, key "tags"), on every
 * list a module declares tagged: whether a row has any tag, and whether one of them is
 * so named. Tags in the trash count for no row.
 */
final readonly class TagRelations implements RelationSource
{
    /**
     * @param iterable<TaggedLists> $lists
     */
    public function __construct(private Tags $tags, #[AutowireIterator(TaggedLists::TAG)] private iterable $lists)
    {
    }

    public function relations(string $list): iterable
    {
        foreach ($this->lists as $lists) {
            $tagged = $lists->taggedLists()[$list] ?? null;
            if ($tagged instanceof TaggedList) {
                $filter = $this->tags->filter($tagged->kind, $tagged->alias);

                yield new Relation('tags', 'tags.relation.tags', within: $filter->within, name: $filter->name, nameLabel: 'tags.relation.name');
            }
        }
    }
}
