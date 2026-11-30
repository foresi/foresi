<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Tests\Shared\Application\View;

use Foresi\Shared\Application\View\InvalidFilter;
use Foresi\Shared\Application\View\ViewRules;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ViewRulesTest extends TestCase
{
    public function testASortKeepsItsFieldsInOrderAndDefaultsToAscending(): void
    {
        self::assertSame([], ViewRules::sort([]));
        self::assertSame(
            [['field' => 'due_date', 'dir' => 'asc'], ['field' => 'number', 'dir' => 'desc'], ['field' => 'total.net', 'dir' => 'asc']],
            ViewRules::sort([['field' => 'due_date'], ['field' => 'number', 'dir' => 'desc'], ['field' => 'total.net', 'dir' => 'asc']]),
        );
    }

    public function testASortHasAtMostThreeFields(): void
    {
        $item = ['field' => 'number'];
        self::assertCount(3, ViewRules::sort([$item, $item, $item]));

        $this->assertInvalid('sort', static fn (): array => ViewRules::sort([$item, $item, $item, $item]));
    }

    /**
     * @return iterable<string, array{list<mixed>, string}>
     */
    public static function badSorts(): iterable
    {
        yield 'not an object' => [['number'], 'sort[0]'];
        yield 'another key' => [[['field' => 'number', 'by' => 'asc']], 'sort[0]'];
        yield 'no field' => [[['dir' => 'asc']], 'sort[0].field'];
        yield 'field not a string' => [[['field' => 5]], 'sort[0].field'];
        yield 'field not a key' => [[['field' => 'Due date']], 'sort[0].field'];
        yield 'direction unknown' => [[['field' => 'number'], ['field' => 'number', 'dir' => 'up']], 'sort[1].dir'];
    }

    /**
     * @param list<mixed> $sort
     */
    #[DataProvider('badSorts')]
    public function testABadSortNamesWhatIsWrong(array $sort, string $path): void
    {
        $this->assertInvalid($path, static fn (): array => ViewRules::sort($sort));
    }

    public function testNoColumnsIsTheListsDefault(): void
    {
        self::assertNull(ViewRules::display(null));
    }

    public function testACalendarIsKeptWithWhetherItHidesTheWeekend(): void
    {
        self::assertSame(['layout' => 'calendar', 'weekends' => false], ViewRules::display(null, layout: 'calendar', weekends: false));
        // A table and a shown weekend are the defaults, left out.
        self::assertNull(ViewRules::display(null, layout: 'list', weekends: true));
        self::assertSame(['columns' => [['key' => 'title']], 'layout' => 'calendar'], ViewRules::display(['title'], layout: 'calendar'));
        $this->assertInvalid('layout', static fn (): ?array => ViewRules::display(null, layout: 'board'));
    }

    public function testColumnsAreKeysOrKeysWithAWidth(): void
    {
        self::assertSame(['columns' => []], ViewRules::display([]));
        self::assertSame(
            ['columns' => [['key' => 'number'], ['key' => 'customer', 'width' => 240], ['key' => 'total']]],
            ViewRules::display(['number', ['key' => 'customer', 'width' => 240], ['key' => 'total', 'width' => null]]),
        );
    }

    public function testAColumnOfARunIsKeptHidden(): void
    {
        self::assertSame(
            ['columns' => [['key' => 'month_1', 'width' => 90, 'hidden' => true], ['key' => 'month_2'], ['key' => 'month_3']]],
            ViewRules::display([['key' => 'month_1', 'width' => 90, 'hidden' => true], ['key' => 'month_2', 'hidden' => false], ['key' => 'month_3', 'hidden' => null]]),
        );
        $this->assertInvalid('columns[0].hidden', static fn (): ?array => ViewRules::display([['key' => 'a', 'hidden' => 1]]));
        $this->assertInvalid('columns[0]', static fn (): ?array => ViewRules::display([['key' => 'a', 'shown' => true]]));
    }

    public function testAWidthIsFromOneToTwoThousandPixels(): void
    {
        self::assertSame(['columns' => [['key' => 'a', 'width' => 1]]], ViewRules::display([['key' => 'a', 'width' => 1]]));
        self::assertSame(['columns' => [['key' => 'a', 'width' => 2000]]], ViewRules::display([['key' => 'a', 'width' => 2000]]));

        foreach ([0, -4, 2001, '240', 24.5] as $width) {
            $this->assertInvalid('columns[0].width', static fn (): ?array => ViewRules::display([['key' => 'a', 'width' => $width]]));
        }
    }

    public function testAViewShowsAtMostFortyColumns(): void
    {
        $display = ViewRules::display(array_fill(0, 40, 'number'));
        self::assertIsArray($display);
        self::assertIsArray($display['columns']);
        self::assertCount(40, $display['columns']);

        $this->assertInvalid('columns', static fn (): ?array => ViewRules::display(array_fill(0, 41, 'number')));
    }

    /**
     * @return iterable<string, array{list<mixed>, string}>
     */
    public static function badColumns(): iterable
    {
        yield 'a number' => [[5], 'columns[0]'];
        yield 'another key' => [[['key' => 'a', 'label' => 'A']], 'columns[0]'];
        yield 'no key' => [[['width' => 20]], 'columns[0].key'];
        yield 'key not a string' => [[['key' => 5]], 'columns[0].key'];
        yield 'key not a key' => [['number', 'Due date'], 'columns[1].key'];
    }

    /**
     * @param list<mixed> $columns
     */
    #[DataProvider('badColumns')]
    public function testABadColumnNamesWhatIsWrong(array $columns, string $path): void
    {
        $this->assertInvalid($path, static fn (): ?array => ViewRules::display($columns));
    }

    public function testAGroupingIsStoredByItsKey(): void
    {
        self::assertSame(['group_by' => 'person'], ViewRules::display(null, 'person'));
        self::assertSame(['columns' => [['key' => 'number']], 'group_by' => 'task'], ViewRules::display(['number'], 'task'));
        $this->assertInvalid('group_by', static fn (): ?array => ViewRules::display(null, 'Not a key'));
    }

    public function testTheQuickFiltersAreStoredOnceEachInTheirOrderAndAtMostFour(): void
    {
        self::assertSame(['pinned' => []], ViewRules::display(null, pinned: []), 'None pins none.');
        self::assertSame(['pinned' => ['due_date', 'paid']], ViewRules::display(null, pinned: ['due_date', 'due_date', 'paid']));
        self::assertSame(['pinned' => ['a', 'b', 'c', 'd']], ViewRules::display(null, pinned: ['a', 'b', 'c', 'd']));
        self::assertNull(ViewRules::display(null), 'Null keeps the list\'s own.');
        $this->assertInvalid('pinned', static fn (): ?array => ViewRules::display(null, pinned: ['a', 'b', 'c', 'd', 'e']));
    }

    public function testAQuickFilterIsNamedByTheKeyOfItsField(): void
    {
        $this->assertInvalid('pinned[1]', static fn (): ?array => ViewRules::display(null, pinned: ['paid', 'Not a key']));
        $this->assertInvalid('pinned[0]', static fn (): ?array => ViewRules::display(null, pinned: [7]));
    }

    private function assertInvalid(string $path, \Closure $call): void
    {
        try {
            $call();
            self::fail('It was accepted.');
        } catch (InvalidFilter $invalid) {
            self::assertSame($path, $invalid->path);
        }
    }
}
