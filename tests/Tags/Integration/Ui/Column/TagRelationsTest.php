<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Tests\Tags\Integration\Ui\Column;

use Foresi\Tags\Contract\TaggedList;
use Foresi\Tags\Contract\TaggedLists;
use Foresi\Tags\Contract\Tags;
use Foresi\Tags\Integration\Ui\Column\TagRelations;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

final class TagRelationsTest extends KernelTestCase
{
    public function testATaggedListIsFilteredByTheNamesOfItsRowsLiveTags(): void
    {
        $relations = [...$this->relations()->relations('notes')];

        self::assertCount(1, $relations);
        $relation = $relations[0];
        $filter = self::getContainer()->get(Tags::class)->filter('fixture_note', 'note');
        self::assertSame('tags', $relation->key);
        self::assertSame('tags.relation.tags', $relation->label);
        self::assertSame($filter->within, $relation->within);
        self::assertSame($filter->name, $relation->name);
        self::assertSame('tags.relation.name', $relation->nameLabel);
        self::assertTrue($relation->many());
    }

    public function testAListNoModuleDeclaresTaggedHasNoTagFilter(): void
    {
        self::assertSame([], [...$this->relations()->relations('invoices')]);
    }

    private function relations(): TagRelations
    {
        return new TagRelations(self::getContainer()->get(Tags::class), [new class implements TaggedLists {
            public function taggedLists(): array
            {
                return ['notes' => new TaggedList('fixture_note', 'note')];
            }
        }]);
    }
}
