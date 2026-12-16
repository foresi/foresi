<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Tests\Ui\Column;

use Foresi\Shared\Contract\View\ListAttribute;
use Foresi\Shared\Contract\View\ListAttributeSource;
use Foresi\Shared\Domain\View\AttributeType;
use Foresi\Tests\Ui\Support\TestColumns;
use Foresi\Ui\Column\DataSourceAttributes;
use Foresi\Ui\Column\ListColumnRegistry;
use Foresi\Ui\Column\RelationSourceRelations;
use Foresi\Ui\Column\RelationTargetRows;
use Foresi\Ui\Contract\Attribute;
use Foresi\Ui\Contract\ColumnLook;
use Foresi\Ui\Contract\ColumnPresentation;
use Foresi\Ui\Contract\DataSource;
use Foresi\Ui\Contract\Relation;
use Foresi\Ui\Contract\RelationSource;
use Foresi\Ui\Contract\RelationTarget;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Translation\IdentityTranslator;

/**
 * The screens show a list attribute (Shared) as a column, formatted by its type unless a
 * ColumnPresentation says how it looks, and the old data sources feed the lists' fields.
 */
final class ListAttributeColumnsTest extends TestCase
{
    public function testAListAttributeWithoutALookIsAColumnFormattedByItsType(): void
    {
        $attribute = Attribute::of($this->due());

        self::assertSame(['due_date', 'invoice.due', AttributeType::Date, 'i.dueDate', true, 20, ['dueDate'], false, true, null, Attribute::MIN_WIDTH, true, false, false, [], false], [
            $attribute->key, $attribute->label, $attribute->type, $attribute->sort, $attribute->defaultVisible, $attribute->defaultPosition, $attribute->aliases,
            $attribute->locked, $attribute->filterable, $attribute->defaultWidth, $attribute->minWidth, $attribute->phone, $attribute->wide, $attribute->truncate, $attribute->tones, $attribute->hasCell(),
        ]);
        self::assertSame('2026-12-01', $attribute->value(['due' => '2026-12-01']));
        self::assertNull($attribute->named());
        self::assertFalse($attribute->available(), 'The context decides, as the data says.');
        self::assertTrue($attribute->available(['due' => true]));
        self::assertFalse($attribute->visibleByDefault());
        self::assertTrue($attribute->visibleByDefault(['first' => true]));
        self::assertSame(['i.dueDate', 'Due d WHERE d.id = i.id', false], [$attribute->filterExpression(), $attribute->within, $attribute->series]);
    }

    public function testALookSaysHowTheColumnShows(): void
    {
        $look = new ColumnLook('state', defaultWidth: 120, minWidth: 80, cell: static fn (array $row): string => '<b>'.self::text($row, 'state').'</b>', phone: false, wide: true, truncate: true, tones: ['paid' => 'green'], named: static fn (array $context): array => [self::text($context, 'month'), '']);
        $attribute = Attribute::of(new ListAttribute('state', 'invoice.state', AttributeType::Enum, static fn (array $row): string => self::text($row, 'state'), options: ['paid' => 'invoice.paid', 'open' => 'invoice.open'], series: true), $look);

        self::assertSame([120, 80, false, true, true, ['paid' => 'green'], true, true], [$attribute->defaultWidth, $attribute->minWidth, $attribute->phone, $attribute->wide, $attribute->truncate, $attribute->tones, $attribute->hasCell(), $attribute->series]);
        self::assertSame('<b>paid</b>', $attribute->cell(['state' => 'paid']));
        self::assertSame(['November', ''], $attribute->named(['month' => 'November']));
        self::assertSame(['green', 'gray'], [$attribute->tone('paid'), $attribute->tone('open')]);
    }

    public function testTheDataOfAnAttributeIsItsListAttribute(): void
    {
        $attribute = new Attribute('total', 'invoice.total', AttributeType::Money, static fn (array $row): int => (int) self::text($row, 'total'), sort: 'i.total', defaultVisible: true, defaultPosition: 40, defaultWidth: 100, aliases: ['sum'], locked: true, available: static fn (array $context): bool => isset($context['ok']), filterable: true, filter: 'i.totalMinor', within: 'Total t WHERE t.i = i', default: static fn (array $context): bool => isset($context['first']), series: true);
        $data = $attribute->data();

        self::assertSame(['total', 'invoice.total', AttributeType::Money, 'i.total', true, 40, ['sum'], true, true, 'i.totalMinor', 'Total t WHERE t.i = i', true], [$data->key, $data->label, $data->type, $data->sort, $data->defaultVisible, $data->defaultPosition, $data->aliases, $data->locked, $data->filterable, $data->filter, $data->within, $data->series]);
        self::assertSame(12, $data->value(['total' => 12]));
        self::assertSame([true, false], [$data->available(['ok' => 1]), $data->available()]);
        self::assertSame([true, false], [$data->visibleByDefault(['first' => 1]), $data->visibleByDefault()]);
        self::assertTrue(new Attribute('a', 'l', AttributeType::Text, static fn (): null => null)->data()->available(), 'Without a closure it is always offered.');
    }

    public function testTheRegistryShowsListAttributesAfterTheDataSourcesWithTheirLooks(): void
    {
        $legacy = new class implements DataSource {
            public function attributes(string $list): iterable
            {
                return 'invoices' === $list ? [new Attribute('number', 'invoice.number', AttributeType::Text, static fn (array $row): string => ListAttributeColumnsTest::text($row, 'number'), defaultVisible: true, defaultPosition: 10, locked: true)] : [];
            }
        };
        $registry = new ListColumnRegistry([$legacy], new IdentityTranslator(), TestColumns::cells(), [
            new DataSourceAttributes([$legacy]),
            $this->source('invoices', [$this->due(), new ListAttribute('note', 'invoice.note', AttributeType::Text, static fn (array $row): string => self::text($row, 'note'), defaultPosition: 30)]),
        ], [$this->presentation('invoices', new ColumnLook('note', defaultWidth: 200, cell: static fn (array $row): string => 'Note: '.self::text($row, 'note'))), $this->presentation('projects', new ColumnLook('due_date', defaultWidth: 999))]);

        $columns = $registry->columns('invoices');

        self::assertSame(['number', 'due_date', 'note'], array_map(static fn (\Foresi\Ui\Contract\Column $column): string => $column->key, $columns), 'The data sources\' attributes are not read twice.');
        self::assertSame([null, 200], [$columns[1]->defaultWidth, $columns[2]->defaultWidth], 'A look of another list does not apply.');
        self::assertSame('Note: hi', $columns[2]->cell(['note' => 'hi']));
        self::assertSame('due_date', $registry->key('invoices', 'dueDate'));
    }

    public function testADataSourceAndAListAttributeOfOneKeyAreRefused(): void
    {
        $legacy = new class implements DataSource {
            public function attributes(string $list): iterable
            {
                return [new Attribute('due_date', 'invoice.due', AttributeType::Date, static fn (): null => null)];
            }
        };
        $registry = new ListColumnRegistry([$legacy], new IdentityTranslator(), TestColumns::cells(), [$this->source('invoices', [$this->due()])]);

        $this->expectExceptionObject(new \LogicException('The list "invoices" has two attributes "due_date".'));
        $registry->columns('invoices');
    }

    public function testTheOldSourcesFeedTheListsData(): void
    {
        $legacy = new class implements DataSource {
            public function attributes(string $list): iterable
            {
                return 'invoices' === $list ? [new Attribute('number', 'invoice.number', AttributeType::Text, static fn (): null => null, sort: 'i.number')] : [];
            }
        };
        $relations = new class implements RelationSource {
            public function relations(string $list): iterable
            {
                return 'invoices' === $list ? [new Relation('lines', 'invoice.lines', within: 'Line l WHERE l.invoice = i', name: 'l.text', nameLabel: 'line.text'), new Relation('customer', 'invoice.customer', target: 'contacts', on: 'i.customer')] : [];
            }
        };
        $target = static fn (string $for, string $root): RelationTarget => new readonly class($for, $root) implements RelationTarget {
            public function __construct(private string $for, private string $root)
            {
            }

            public function root(string $list): ?string
            {
                return $list === $this->for ? $this->root : null;
            }
        };

        $attributes = iterator_to_array(new DataSourceAttributes([$legacy, $legacy])->attributes('invoices'), false);
        self::assertSame(['number', 'number'], array_map(static fn (ListAttribute $a): string => $a->key, $attributes));
        self::assertSame('i.number', $attributes[0]->sort);
        self::assertSame([], iterator_to_array(new DataSourceAttributes([$legacy])->attributes('projects'), false));

        $related = iterator_to_array(new RelationSourceRelations([$relations])->relations('invoices'), false);
        self::assertSame([
            ['lines', 'invoice.lines', 'Line l WHERE l.invoice = i', null, null, 'l.text', 'line.text'],
            ['customer', 'invoice.customer', null, 'contacts', 'i.customer', null, 'ui.view_filter.name'],
        ], array_map(static fn (\Foresi\Shared\Contract\View\ListRelation $r): array => [$r->key, $r->label, $r->within, $r->target, $r->on, $r->name, $r->nameLabel], $related));

        $rows = new RelationTargetRows([$target('projects', 'Project x'), $target('contacts', 'Party p'), $target('contacts', 'Other o')]);
        self::assertSame('Party p', $rows->root('contacts'));
        self::assertNull($rows->root('deals'));
    }

    private function due(): ListAttribute
    {
        return new ListAttribute('due_date', 'invoice.due', AttributeType::Date, static fn (array $row): string => self::text($row, 'due'), sort: 'i.dueDate', defaultVisible: true, defaultPosition: 20, aliases: ['dueDate'], available: static fn (array $context): bool => isset($context['due']), filterable: true, within: 'Due d WHERE d.id = i.id', default: static fn (array $context): bool => isset($context['first']));
    }

    /**
     * @param list<ListAttribute> $attributes
     */
    private function source(string $list, array $attributes): ListAttributeSource
    {
        return new readonly class($list, $attributes) implements ListAttributeSource {
            /**
             * @param list<ListAttribute> $attributes
             */
            public function __construct(private string $list, private array $attributes)
            {
            }

            public function attributes(string $list): iterable
            {
                return $list === $this->list ? $this->attributes : [];
            }
        };
    }

    private function presentation(string $list, ColumnLook $look): ColumnPresentation
    {
        return new readonly class($list, $look) implements ColumnPresentation {
            public function __construct(private string $list, private ColumnLook $look)
            {
            }

            public function presentation(string $list): iterable
            {
                return $list === $this->list ? [$this->look] : [];
            }
        };
    }

    /**
     * @param array<array-key, mixed> $row
     */
    public static function text(array $row, string $key): string
    {
        $value = $row[$key] ?? null;

        return \is_scalar($value) ? (string) $value : '';
    }
}
