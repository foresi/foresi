<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Tests\Shared\Contract\View;

use Foresi\Shared\Contract\View\ListAttribute;
use Foresi\Shared\Contract\View\ListRelation;
use Foresi\Shared\Domain\View\AttributeType;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ListAttributeTest extends TestCase
{
    public function testItReadsTheValueOfARowInTheListsContext(): void
    {
        $attribute = new ListAttribute('due_date', 'invoice.due', AttributeType::Text, static fn (array $row, array $context): string => self::text($row, 'due').self::text($context, 'suffix'));

        self::assertSame('2026-12-01!', $attribute->value(['due' => '2026-12-01'], ['suffix' => '!']));
        self::assertSame('2026-12-01', $attribute->value(['due' => '2026-12-01']));
    }

    public function testItIsShownByDefaultOnlyWhenDefaultVisibleAndTheContextAgrees(): void
    {
        $value = static fn (): null => null;

        self::assertFalse(new ListAttribute('a', 'l', AttributeType::Text, $value)->visibleByDefault());
        self::assertTrue(new ListAttribute('a', 'l', AttributeType::Text, $value, defaultVisible: true)->visibleByDefault());
        $first = new ListAttribute('a', 'l', AttributeType::Text, $value, defaultVisible: true, default: static fn (array $context): bool => true === ($context['first'] ?? false));
        self::assertTrue($first->visibleByDefault(['first' => true]));
        self::assertFalse($first->visibleByDefault());
        self::assertFalse(new ListAttribute('a', 'l', AttributeType::Text, $value, default: static fn (): bool => true)->visibleByDefault(), 'Only an attribute shown by default may be hidden by the context.');
    }

    public function testTheContextDecidesWhetherItIsOffered(): void
    {
        $attribute = new ListAttribute('firm', 'l', AttributeType::Text, static fn (): null => null, available: static fn (array $context): bool => true === ($context['severalFirms'] ?? false));

        self::assertTrue($attribute->available(['severalFirms' => true]));
        self::assertFalse($attribute->available());
        self::assertTrue(new ListAttribute('a', 'l', AttributeType::Text, static fn (): null => null)->available());
    }

    public function testItSortsAndFiltersByItsExpressions(): void
    {
        $value = static fn (): null => null;

        self::assertFalse(new ListAttribute('a', 'l', AttributeType::Text, $value)->sortable());
        self::assertTrue(new ListAttribute('a', 'l', AttributeType::Text, $value, sort: 'i.a')->sortable());
        self::assertNull(new ListAttribute('a', 'l', AttributeType::Text, $value, sort: 'i.a')->filterExpression(), 'Not filterable.');
        self::assertSame('i.a', new ListAttribute('a', 'l', AttributeType::Text, $value, sort: 'i.a', filterable: true)->filterExpression());
        self::assertSame('LOWER(i.a)', new ListAttribute('a', 'l', AttributeType::Text, $value, sort: 'i.a', filterable: true, filter: 'LOWER(i.a)')->filterExpression());
    }

    public function testItKeepsWhatItIsGiven(): void
    {
        $attribute = new ListAttribute('status', 'invoice.status', AttributeType::Enum, static fn (): null => null, sort: 'i.status', defaultVisible: true, defaultPosition: 30, options: ['paid' => 'invoice.paid'], aliases: ['state'], locked: true, filterable: true, within: 'Foo f WHERE f.id = i.id', series: true);

        self::assertSame(['status', 'invoice.status', AttributeType::Enum, 'i.status', true, 30, ['paid' => 'invoice.paid'], ['state'], true, true, null, 'Foo f WHERE f.id = i.id', true], [$attribute->key, $attribute->label, $attribute->type, $attribute->sort, $attribute->defaultVisible, $attribute->defaultPosition, $attribute->options, $attribute->aliases, $attribute->locked, $attribute->filterable, $attribute->filter, $attribute->within, $attribute->series]);
    }

    /**
     * @return iterable<string, array{\Closure(): ListAttribute, string}>
     */
    public static function invalid(): iterable
    {
        $value = static fn (): null => null;
        yield 'a key that is not snake_case' => [static fn (): ListAttribute => new ListAttribute('dueDate', 'l', AttributeType::Text, $value), 'snake_case'];
        yield 'a key with a trailing dot' => [static fn (): ListAttribute => new ListAttribute('customer.', 'l', AttributeType::Text, $value), 'snake_case'];
        yield 'an alias that is the key' => [static fn (): ListAttribute => new ListAttribute('due', 'l', AttributeType::Text, $value, aliases: ['due']), 'older key'];
        yield 'an alias with a dash' => [static fn (): ListAttribute => new ListAttribute('due', 'l', AttributeType::Text, $value, aliases: ['due-date']), 'older key'];
        yield 'no label' => [static fn (): ListAttribute => new ListAttribute('due', '', AttributeType::Text, $value), 'label'];
        yield 'an empty sort' => [static fn (): ListAttribute => new ListAttribute('due', 'l', AttributeType::Text, $value, sort: ''), 'sort expression'];
        yield 'an enum without options' => [static fn (): ListAttribute => new ListAttribute('due', 'l', AttributeType::Enum, $value), 'enum'];
        yield 'a multi-enum without options' => [static fn (): ListAttribute => new ListAttribute('due', 'l', AttributeType::MultiEnum, $value), 'enum'];
        yield 'options of a text' => [static fn (): ListAttribute => new ListAttribute('due', 'l', AttributeType::Text, $value, options: ['a' => 'b']), 'enum'];
        yield 'an empty filter' => [static fn (): ListAttribute => new ListAttribute('due', 'l', AttributeType::Text, $value, filter: ''), 'filter expression'];
        yield 'an empty within' => [static fn (): ListAttribute => new ListAttribute('due', 'l', AttributeType::Text, $value, within: ''), 'filter expression'];
        yield 'filterable by nothing' => [static fn (): ListAttribute => new ListAttribute('due', 'l', AttributeType::Text, $value, filterable: true), 'filterable'];
    }

    #[DataProvider('invalid')]
    public function testItRefusesWhatCannotBeAListsAttribute(\Closure $make, string $message): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessageIsOrContains($message);

        $make();
    }

    public function testAKeyMayJoinARelationToAnAttribute(): void
    {
        self::assertSame('customer.city', new ListAttribute('customer.city', 'l', AttributeType::Text, static fn (): null => null, filterable: true, filter: 'p.city')->key);
    }

    public function testARelationIsToOneRecordOrToMany(): void
    {
        self::assertFalse(new ListRelation('customer', 'l', target: 'party.contacts', on: 'i.customer')->many());
        self::assertTrue(new ListRelation('invoices', 'l', within: 'Invoice i WHERE i.customer = p')->many());
        self::assertSame('ui.view_filter.name', new ListRelation('invoices', 'l', within: 'Invoice i WHERE i.customer = p')->nameLabel);
    }

    /**
     * @return iterable<string, array{\Closure(): ListRelation, string}>
     */
    public static function invalidRelations(): iterable
    {
        yield 'a key that is not snake_case' => [static fn (): ListRelation => new ListRelation('Customer', 'l', target: 't', on: 'i.c'), 'snake_case'];
        yield 'no label' => [static fn (): ListRelation => new ListRelation('customer', '', target: 't', on: 'i.c'), 'label'];
        yield 'neither one nor many' => [static fn (): ListRelation => new ListRelation('customer', 'l'), 'to one record'];
        yield 'to one without on' => [static fn (): ListRelation => new ListRelation('customer', 'l', target: 't'), 'to one record'];
        yield 'to one with an empty on' => [static fn (): ListRelation => new ListRelation('customer', 'l', target: 't', on: ''), 'to one record'];
        yield 'both' => [static fn (): ListRelation => new ListRelation('customer', 'l', within: 'A a WHERE a.x = i', target: 't', on: 'i.c'), 'to one record'];
        yield 'to one with a name' => [static fn (): ListRelation => new ListRelation('customer', 'l', target: 't', on: 'i.c', name: 'p.name'), 'to one record'];
        yield 'to many without WHERE' => [static fn (): ListRelation => new ListRelation('invoices', 'l', within: 'Invoice i'), 'to one record'];
        yield 'to many with an empty name' => [static fn (): ListRelation => new ListRelation('invoices', 'l', within: 'Invoice i WHERE i.c = p', name: ''), 'cannot be empty'];
    }

    #[DataProvider('invalidRelations')]
    public function testItRefusesWhatCannotBeARelation(\Closure $make, string $message): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessageIsOrContains($message);

        $make();
    }

    /**
     * @param array<array-key, mixed> $row
     */
    private static function text(array $row, string $key): string
    {
        $value = $row[$key] ?? null;

        return \is_scalar($value) ? (string) $value : '';
    }
}
