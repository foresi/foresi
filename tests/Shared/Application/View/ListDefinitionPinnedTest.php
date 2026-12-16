<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Tests\Shared\Application\View;

use Foresi\Shared\Application\View\Condition;
use Foresi\Shared\Application\View\DefaultView;
use Foresi\Shared\Application\View\Field;
use Foresi\Shared\Application\View\FieldType;
use Foresi\Shared\Application\View\InvalidFilter;
use Foresi\Shared\Application\View\ListDefinition;
use Foresi\Shared\Application\View\ViewFilter;
use PHPUnit\Framework\TestCase;

/**
 * The quick filters a list pins by default, which every view that keeps none of its own shows.
 */
final class ListDefinitionPinnedTest extends TestCase
{
    public function testAListPinsItsDefaultQuickFiltersUnderTheirKeys(): void
    {
        $list = $this->list(['customer', 'due']);

        self::assertSame(['customer', 'due_date'], $list->pinned, 'An alias names its field.');
        self::assertSame([], $this->list()->pinned, 'A list may pin none.');
        self::assertSame(['customer', 'due_date', 'paid', 'number'], $this->list(['customer', 'due_date', 'paid', 'number'])->pinned, 'A list may pin four.');
        self::assertSame(['customer', 'paid'], $this->list(['customer', 'customer', 'paid'])->pinned, 'A field pinned twice is pinned once.');
        self::assertSame(['due_date', 'paid'], $this->list(['due', 'due_date', 'paid'])->pinned, 'So is a field pinned under its key and an alias.');
    }

    public function testAPinOfAFieldTheListLacksIsLeftOutAndNamed(): void
    {
        $list = $this->list(['colour', 'customer']);

        self::assertSame(['customer'], $list->pinned);
        self::assertSame(['colour'], $list->unavailable, 'A field of a data source is absent without the screens.');
        self::assertSame([], $this->list(['customer'])->unavailable);
    }

    public function testADefaultViewOnAFieldTheListLacksIsLeftOutAndNamed(): void
    {
        $paid = new DefaultView('paid', 'Paid', new ViewFilter([new Condition('paid', 'is', true)]), position: 1);
        $colour = new DefaultView('red', 'Red', new ViewFilter([new Condition('customer', 'contains', 'a'), new Condition('colour', 'is', 'red')]), position: 2);
        $list = new ListDefinition('test.items', [new Field('customer', FieldType::Text, 'Customer'), new Field('paid', FieldType::Boolean, 'Paid')], [new DefaultView('all', 'All'), $paid, $colour]);

        self::assertSame(['all', 'paid'], array_map(static fn (DefaultView $view): string => $view->slug, $list->defaults));
        self::assertSame(['red'], $list->unavailableViews, 'A field of a data source is absent without the screens.');
    }

    public function testADefaultViewWithABadConditionOnAFieldTheListHasIsStillRefused(): void
    {
        $this->expectException(InvalidFilter::class);

        new ListDefinition('test.items', [new Field('paid', FieldType::Boolean, 'Paid')], [new DefaultView('all', 'All'), new DefaultView('paid', 'Paid', new ViewFilter([new Condition('paid', 'contains', 'x')]), position: 1)]);
    }

    public function testAListPinsAtMostFour(): void
    {
        $this->expectExceptionMessageIsOrContains('pins at most 4 quick filters');

        $this->list(['customer', 'due_date', 'paid', 'number', 'customer']);
    }

    public function testAStoredListIsReadAsTheListStillHasItAndNoneStoredIsTheListsOwn(): void
    {
        $list = $this->list(['customer']);

        self::assertSame(['customer'], $list->pinnedOf(null));
        self::assertSame(['customer'], $list->pinnedOf('not a list'));
        self::assertSame([], $list->pinnedOf([]));
        self::assertSame(['due_date', 'paid'], $list->pinnedOf(['due', 'gone', 'paid', 'due_date', 7]));
        self::assertSame(['customer', 'due_date', 'paid', 'number'], $list->pinnedOf(['customer', 'due_date', 'paid', 'number', 'customer']));
        self::assertSame(['kind', 'customer', 'due_date', 'paid'], $list->pinnedOf(['kind', 'customer', 'due_date', 'paid', 'number']), 'At most four are read.');
    }

    /**
     * @param list<string> $pinned
     */
    private function list(array $pinned = []): ListDefinition
    {
        return new ListDefinition('test.items', [
            new Field('customer', FieldType::Text, 'Customer'),
            new Field('due_date', FieldType::Date, 'Due date', aliases: ['due']),
            new Field('paid', FieldType::Boolean, 'Paid'),
            new Field('number', FieldType::Text, 'Number'),
            new Field('kind', FieldType::Text, 'Kind'),
        ], [new DefaultView('all', 'All')], $pinned);
    }
}
