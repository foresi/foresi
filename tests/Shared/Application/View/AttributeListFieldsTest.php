<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Tests\Shared\Application\View;

use Foresi\Shared\Application\View\AttributeListColumns;
use Foresi\Shared\Application\View\AttributeListFields;
use Foresi\Shared\Application\View\Field;
use Foresi\Shared\Application\View\FieldType;
use Foresi\Shared\Contract\View\ListAttribute;
use Foresi\Shared\Contract\View\ListAttributeSource;
use Foresi\Shared\Contract\View\ListRelation;
use Foresi\Shared\Contract\View\ListRelationSource;
use Foresi\Shared\Contract\View\ListRelationTarget;
use Foresi\Shared\Domain\View\AttributeType;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Translation\Loader\ArrayLoader;
use Symfony\Component\Translation\Translator;

/**
 * A list's fields and its API columns are made of its attributes alone, so they hold with or
 * without the screens.
 */
final class AttributeListFieldsTest extends TestCase
{
    public function testTheAttributesComeInTheirDefaultPositionThenInTheOrderDeclared(): void
    {
        $fields = $this->fields($this->source('invoices', [
            $this->attribute('total', position: 20),
            $this->attribute('number', position: 10),
            $this->attribute('note', position: 20),
        ]), $this->source('invoices', [$this->attribute('due', position: 15)]));

        self::assertSame(['number', 'due', 'total', 'note'], array_map(static fn (ListAttribute $a): string => $a->key, $fields->attributes('invoices')));
        self::assertSame([], $fields->attributes('projects'));
    }

    public function testAKeyOrAnAliasNamesTheAttribute(): void
    {
        $fields = $this->fields($this->source('invoices', [$this->attribute('due_date', aliases: ['dueDate'])]));

        self::assertSame('due_date', $fields->key('invoices', 'due_date'));
        self::assertSame('due_date', $fields->key('invoices', 'dueDate'));
        self::assertNull($fields->key('invoices', 'issued'));
    }

    public function testTwoAttributesOfOneKeyAreRefused(): void
    {
        $fields = $this->fields($this->source('invoices', [$this->attribute('due')]), $this->source('invoices', [$this->attribute('due')]));

        $this->expectExceptionObject(new \LogicException('The list "invoices" has two attributes "due".'));
        $fields->attributes('invoices');
    }

    public function testAnAliasOfAnotherAttributesKeyIsRefused(): void
    {
        $fields = $this->fields($this->source('invoices', [$this->attribute('due'), $this->attribute('issued', aliases: ['due'])]));

        $this->expectExceptionObject(new \LogicException('The list "invoices" names two attributes "due".'));
        $fields->key('invoices', 'due');
    }

    public function testEachFilterableAttributeIsAFieldOfItsType(): void
    {
        $fields = $this->fields($this->source('invoices', [
            $this->attribute('number', AttributeType::Text, filter: 'i.number'),
            $this->attribute('email', AttributeType::Email, filter: 'i.email'),
            $this->attribute('phone', AttributeType::Phone, filter: 'i.phone'),
            $this->attribute('web', AttributeType::Url, filter: 'i.web'),
            $this->attribute('country', AttributeType::Country, filter: 'i.country'),
            $this->attribute('count', AttributeType::Number, filter: 'i.count'),
            $this->attribute('total', AttributeType::Money, filter: 'i.total'),
            $this->attribute('due', AttributeType::Date, filter: 'i.due'),
            $this->attribute('sent', AttributeType::DateTime, filter: 'i.sent'),
            $this->attribute('state', AttributeType::Enum, filter: 'i.state', options: ['open' => 'invoice.open', 'void' => 'invoice.void']),
            $this->attribute('kinds', AttributeType::MultiEnum, filter: 'i.kinds', options: ['a' => 'invoice.a']),
            $this->attribute('paid', AttributeType::Boolean, filter: 'i.paid'),
            $this->attribute('customer', AttributeType::Reference, filter: 'i.customer'),
            $this->attribute('shown', AttributeType::Text),
        ]));

        $own = $fields->fields('invoices');

        self::assertSame([
            ['number', FieldType::Text, 1], ['email', FieldType::Text, 1], ['phone', FieldType::Text, 1], ['web', FieldType::Text, 1], ['country', FieldType::Text, 1],
            ['count', FieldType::Number, 1], ['total', FieldType::Number, 100], ['due', FieldType::Date, 1], ['sent', FieldType::Date, 1],
            ['state', FieldType::Enum, 1], ['kinds', FieldType::MultiEnum, 1], ['paid', FieldType::Boolean, 1],
        ], array_map(static fn (Field $field): array => [$field->key, $field->type, $field->scale], $own), 'A reference is its module\'s, and an attribute that is not filterable is no field.');
        self::assertSame(['open', 'void'], $own[9]->options);
        self::assertSame(['open' => 'invoice.open', 'void' => 'invoice.void'], $own[9]->optionLabels);
    }

    public function testAFieldCarriesTheAttributesExpressionAliasesAndRow(): void
    {
        $field = $this->fields($this->source('invoices', [
            new ListAttribute('email', 'contact.email', AttributeType::Email, static fn (): null => null, sort: 'e.address', aliases: ['mail'], filterable: true, within: 'Email e WHERE e.contact = i.contact'),
        ]))->fields('invoices')[0];

        self::assertSame(['email', 'contact.email', ['mail'], 'e.address', 'Email e WHERE e.contact = i.contact', null], [$field->key, $field->label, $field->aliases, $field->expression, $field->within, $field->group]);
    }

    public function testARelationToManyIsAFieldOfWhetherThereAreAnyAndOfTheirName(): void
    {
        $fields = $this->related([$this->source('contacts', [$this->attribute('name', filter: 'p.name')])], [$this->relations('contacts', [
            new ListRelation('invoices', 'contact.invoices', within: 'Invoice i WHERE i.customer = p', name: 'i.number', nameLabel: 'invoice.number'),
            new ListRelation('deals', 'contact.deals', within: 'Deal d WHERE d.client = p'),
        ])], )->fields('contacts');

        self::assertSame([
            ['name', FieldType::Text, 'p.name', null, null],
            ['invoices', FieldType::Relation, null, 'Invoice i WHERE i.customer = p', null],
            ['invoices.name', FieldType::Text, 'i.number', 'Invoice i WHERE i.customer = p', 'contact.invoices'],
            ['deals', FieldType::Relation, null, 'Deal d WHERE d.client = p', null],
        ], array_map(static fn (Field $field): array => [$field->key, $field->type, $field->expression, $field->within, $field->group], $fields));
        self::assertSame(['invoice.number', ['contains', 'does_not_contain', 'is', 'is_not']], [$fields[2]->label, $fields[2]->operators]);
    }

    public function testARelationToOneRecordOffersTheFieldsOfItsTargetReadInItsRow(): void
    {
        $fields = $this->related([$this->source('invoices', [$this->attribute('number', filter: 'i.number')]),
            $this->source('contacts', [
                $this->attribute('city', filter: 'p.city'),
                new ListAttribute('email', 'contact.email', AttributeType::Email, static fn (): null => null, filterable: true, filter: 'e.address', within: 'Email e WHERE e.contact = p'),
                $this->attribute('state', AttributeType::Enum, filter: 'p.state', options: ['a' => 'contact.a']),
            ])], [$this->relations('invoices', [new ListRelation('customer', 'invoice.customer', target: 'contacts', on: 'i.customer')])],
            [$this->target('projects', 'Project x'), $this->target('contacts', ' Foresi\Party\Domain\Party p ')], )->fields('invoices');

        self::assertSame([
            ['number', null, null],
            ['customer.city', 'Foresi\Party\Domain\Party p WHERE p = i.customer', 'invoice.customer'],
            ['customer.email', 'Foresi\Party\Domain\Party p, Email e WHERE (p = i.customer) AND (e.contact = p)', 'invoice.customer'],
            ['customer.state', 'Foresi\Party\Domain\Party p WHERE p = i.customer', 'invoice.customer'],
        ], array_map(static fn (Field $field): array => [$field->key, $field->within, $field->group], $fields));
        self::assertSame(['p.city', 'label.city'], [$fields[1]->expression, $fields[1]->label]);
        self::assertSame([['a'], ['a' => 'contact.a']], [$fields[3]->options, $fields[3]->optionLabels]);
    }

    public function testARelationToAListNobodyTargetsHasNoFields(): void
    {
        $fields = $this->related([$this->source('contacts', [$this->attribute('city', filter: 'p.city')])], [$this->relations('invoices', [new ListRelation('customer', 'invoice.customer', target: 'contacts', on: 'i.customer')])]);

        self::assertSame([], $fields->fields('invoices'));
    }

    public function testATargetRowThatIsNotAnEntityAndAnAliasIsRefused(): void
    {
        $fields = $this->related([], [$this->relations('invoices', [new ListRelation('customer', 'invoice.customer', target: 'contacts', on: 'i.customer')])],
            [$this->target('contacts', 'Party')], );

        $this->expectExceptionObject(new \LogicException('The row of list "contacts" is "<entity> <alias>".'));
        $fields->fields('invoices');
    }

    public function testARelatedAttributeThatDoesNotReadInARowIsRefused(): void
    {
        $fields = $this->related([$this->source('contacts', [new ListAttribute('email', 'l', AttributeType::Email, static fn (): null => null, filterable: true, filter: 'e.address', within: 'Email e')])], [$this->relations('invoices', [new ListRelation('customer', 'invoice.customer', target: 'contacts', on: 'i.customer')])],
            [$this->target('contacts', 'Party p')], );

        $this->expectExceptionObject(new \LogicException('A relation and an attribute read in "<entity> <alias> WHERE <correlation>".'));
        $fields->fields('invoices');
    }

    public function testTheColumnsAreTheAttributesLabelledInEnglish(): void
    {
        $translator = new Translator('cs');
        $translator->addLoader('array', new ArrayLoader());
        $translator->addResource('array', ['invoice.number' => 'Number'], 'en');
        $translator->addResource('array', ['invoice.number' => 'Číslo'], 'cs');
        $fields = $this->fields($this->source('invoices', [
            new ListAttribute('number', 'invoice.number', AttributeType::Text, static fn (): null => null, sort: 'i.number', defaultVisible: true, aliases: ['no'], locked: true),
            $this->attribute('note', position: 5),
        ]));
        $columns = new AttributeListColumns($fields, $translator);

        self::assertSame([
            ['key' => 'number', 'label' => 'Number', 'sortable' => true, 'default' => true, 'locked' => true],
            ['key' => 'note', 'label' => 'label.note', 'sortable' => false, 'default' => false, 'locked' => false],
        ], $columns->columns('invoices'));
        self::assertSame('number', $columns->key('invoices', 'no'));
        self::assertNull($columns->key('invoices', 'gone'));
    }

    private function fields(ListAttributeSource ...$sources): AttributeListFields
    {
        return new AttributeListFields(array_values($sources));
    }

    /**
     * @param list<ListAttributeSource> $sources
     * @param list<ListRelationSource>  $relations
     * @param list<ListRelationTarget>  $targets
     */
    private function related(array $sources, array $relations, array $targets = []): AttributeListFields
    {
        return new AttributeListFields($sources, $relations, $targets);
    }

    /**
     * @param array<string, string> $options
     * @param list<string>          $aliases
     */
    private function attribute(string $key, AttributeType $type = AttributeType::Text, ?string $filter = null, int $position = 0, array $options = [], array $aliases = []): ListAttribute
    {
        return new ListAttribute($key, 'label.'.$key, $type, static fn (): null => null, defaultPosition: $position, options: $options, aliases: $aliases, filterable: null !== $filter, filter: $filter);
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

    /**
     * @param list<ListRelation> $relations
     */
    private function relations(string $list, array $relations): ListRelationSource
    {
        return new readonly class($list, $relations) implements ListRelationSource {
            /**
             * @param list<ListRelation> $relations
             */
            public function __construct(private string $list, private array $relations)
            {
            }

            public function relations(string $list): iterable
            {
                return $list === $this->list ? $this->relations : [];
            }
        };
    }

    private function target(string $list, string $root): ListRelationTarget
    {
        return new readonly class($list, $root) implements ListRelationTarget {
            public function __construct(private string $list, private string $root)
            {
            }

            public function root(string $list): ?string
            {
                return $list === $this->list ? $this->root : null;
            }
        };
    }
}
