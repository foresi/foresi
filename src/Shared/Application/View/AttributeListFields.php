<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Shared\Application\View;

use Foresi\Shared\Contract\View\ListAttribute;
use Foresi\Shared\Contract\View\ListAttributeSource;
use Foresi\Shared\Contract\View\ListRelation;
use Foresi\Shared\Contract\View\ListRelationSource;
use Foresi\Shared\Contract\View\ListRelationTarget;
use Foresi\Shared\Domain\View\AttributeType;
use Symfony\Component\DependencyInjection\Attribute\AsTaggedItem;
use Symfony\Component\DependencyInjection\Attribute\AutowireIterator;

/**
 * The attributes of a list (ListAttributeSource, spec DS1) and the fields made of them (D4),
 * with or without the screens.
 *
 * The attributes are in their default order: by default position, then in the order the
 * sources declare them.
 *
 * A field is a filterable attribute: a text, an e-mail, a phone, a web address and a country
 * compare as text; an amount as a number in whole units, its expression holding minor ones; a
 * date and a time as a day. A reference is left to its module, which knows the picker it needs.
 *
 * Then the fields of the list's relations (spec DS6): of a relation to one record, every field
 * of its target's list, keyed and labelled after the relation ("customer.city", "Customer:
 * City") and read in the target's row, and in the target's own related row where the attribute
 * reads in one; of a relation to many, whether the row has related records, and the name of
 * one when the relation gives it. One hop: a target's relations are not followed.
 *
 * They come right after the list's own fields, before those of other catalogues, whichever
 * order the modules load in.
 */
#[AsTaggedItem(priority: 100)]
final class AttributeListFields implements ListFieldCatalog
{
    /** What an amount in whole units is multiplied by to compare with its minor units. */
    private const int MINOR_UNITS = 100;

    /** @var array<string, array{attributes: list<ListAttribute>, keys: array<string, string>}> by list */
    private array $lists = [];

    /**
     * @param iterable<ListAttributeSource> $sources
     * @param iterable<ListRelationSource>  $relations
     * @param iterable<ListRelationTarget>  $targets
     */
    public function __construct(
        #[AutowireIterator(ListAttributeSource::TAG)]
        private readonly iterable $sources = [],
        #[AutowireIterator(ListRelationSource::TAG)]
        private readonly iterable $relations = [],
        #[AutowireIterator(ListRelationTarget::TAG)]
        private readonly iterable $targets = [],
    ) {
    }

    /**
     * Every attribute of a list, available or not, in the default order.
     *
     * @return list<ListAttribute>
     */
    public function attributes(string $listKey): array
    {
        return $this->list($listKey)['attributes'];
    }

    /**
     * The key of an attribute of the list named by its key or by an alias, such as "issueDate"
     * for "issue_date"; null for none.
     */
    public function key(string $listKey, string $name): ?string
    {
        return $this->list($listKey)['keys'][$name] ?? null;
    }

    public function fields(string $listKey): array
    {
        $fields = $this->own($listKey);
        foreach ($this->relations as $source) {
            foreach ($source->relations($listKey) as $relation) {
                $fields = [...$fields, ...$this->related($relation)];
            }
        }

        return $fields;
    }

    /**
     * @return array{attributes: list<ListAttribute>, keys: array<string, string>}
     */
    private function list(string $listKey): array
    {
        if (isset($this->lists[$listKey])) {
            return $this->lists[$listKey];
        }
        $attributes = [];
        foreach ($this->sources as $source) {
            foreach ($source->attributes($listKey) as $attribute) {
                if (isset($attributes[$attribute->key])) {
                    throw new \LogicException(\sprintf('The list "%s" has two attributes "%s".', $listKey, $attribute->key));
                }
                $attributes[$attribute->key] = $attribute;
            }
        }
        $attributes = array_values($attributes);
        // usort is stable since PHP 8.0, so equal positions keep the declared order.
        usort($attributes, static fn (ListAttribute $a, ListAttribute $b): int => $a->defaultPosition <=> $b->defaultPosition);
        $keys = [];
        foreach ($attributes as $attribute) {
            $keys[$attribute->key] = $attribute->key;
        }
        foreach ($attributes as $attribute) {
            foreach ($attribute->aliases as $alias) {
                if (isset($keys[$alias])) {
                    throw new \LogicException(\sprintf('The list "%s" names two attributes "%s".', $listKey, $alias));
                }
                $keys[$alias] = $attribute->key;
            }
        }

        return $this->lists[$listKey] = ['attributes' => $attributes, 'keys' => $keys];
    }

    /**
     * @return list<Field>
     */
    private function own(string $listKey): array
    {
        $fields = [];
        foreach ($this->attributes($listKey) as $attribute) {
            $field = $this->field($attribute);
            if ($field instanceof Field) {
                $fields[] = $field;
            }
        }

        return $fields;
    }

    /**
     * @return list<Field>
     */
    private function related(ListRelation $relation): array
    {
        if ($relation->many()) {
            $fields = [new Field($relation->key, FieldType::Relation, $relation->label, within: (string) $relation->within)];
            if (null !== $relation->name) {
                $fields[] = new Field($relation->key.'.name', FieldType::Text, $relation->nameLabel, ['contains', 'does_not_contain', 'is', 'is_not'], expression: $relation->name, within: (string) $relation->within, group: $relation->label);
            }

            return $fields;
        }
        $target = (string) $relation->target;
        $root = $this->root($target);
        if (null === $root) {
            return [];
        }
        $within = $root[0].' '.$root[1].' WHERE '.$root[1].' = '.$relation->on;

        return array_map(static fn (Field $field): Field => new Field(
            $relation->key.'.'.$field->key,
            $field->type,
            $field->label,
            $field->operators,
            $field->options,
            $field->optionLabels,
            $field->source,
            expression: $field->expression,
            within: self::joined($within, $field->within),
            scale: $field->scale,
            group: $relation->label,
        ), $this->own($target));
    }

    /**
     * The entity and the alias of the row a list's attributes read, given by its target.
     *
     * @return array{string, string}|null
     */
    private function root(string $list): ?array
    {
        foreach ($this->targets as $target) {
            $root = $target->root($list);
            if (null !== $root) {
                if (1 !== preg_match('/^\s*(\S+)\s+([A-Za-z_]\w*)\s*$/', $root, $match)) {
                    throw new \LogicException(\sprintf('The row of list "%s" is "<entity> <alias>".', $list));
                }

                return [$match[1], $match[2]];
            }
        }

        return null;
    }

    /**
     * The rows a field of a related record reads in: the relation's, and the target attribute's
     * own related row after it, such as a contact's billing address.
     */
    private static function joined(string $relation, ?string $attribute): string
    {
        if (null === $attribute) {
            return $relation;
        }
        $split = '/^(.+?)\s+WHERE\s+(.+)$/is';
        if (1 !== preg_match($split, $relation, $one) || 1 !== preg_match($split, $attribute, $other)) {
            throw new \LogicException('A relation and an attribute read in "<entity> <alias> WHERE <correlation>".');
        }

        return $one[1].', '.$other[1].' WHERE ('.$one[2].') AND ('.$other[2].')';
    }

    private function field(ListAttribute $attribute): ?Field
    {
        $expression = $attribute->filterExpression();
        if (null === $expression) {
            return null;
        }
        $type = match ($attribute->type) {
            AttributeType::Text, AttributeType::Email, AttributeType::Phone, AttributeType::Url, AttributeType::Country => FieldType::Text,
            AttributeType::Number, AttributeType::Money => FieldType::Number,
            AttributeType::Date, AttributeType::DateTime => FieldType::Date,
            AttributeType::Enum => FieldType::Enum,
            AttributeType::MultiEnum => FieldType::MultiEnum,
            AttributeType::Boolean => FieldType::Boolean,
            AttributeType::Reference => null,
        };
        if (null === $type) {
            return null;
        }

        return new Field(
            $attribute->key,
            $type,
            $attribute->label,
            options: array_map(strval(...), array_keys($attribute->options)),
            optionLabels: array_combine(array_map(strval(...), array_keys($attribute->options)), $attribute->options),
            aliases: $attribute->aliases,
            expression: $expression,
            within: $attribute->within,
            scale: AttributeType::Money === $attribute->type ? self::MINOR_UNITS : 1,
        );
    }
}
