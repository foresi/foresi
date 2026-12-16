<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Shared\Contract\View;

use Foresi\Shared\Domain\View\AttributeType;

/**
 * One attribute of a list (spec DS1): what the list knows of each of its rows, such as the due
 * date of an invoice, with or without the screens. The filters, the sorts, the default views
 * and the API's description of the list are made of these. How a column of it looks (its
 * width, a cell of its own, its tones) is the screens' (Ui's ColumnPresentation), which format
 * it by its type unless they say otherwise (DS4).
 *
 * The key is stable and snake_case, a dot joining a relation to an attribute of its target
 * (DS2): a saved view keeps its columns by key, never by position. Aliases are older keys that
 * still name the attribute, such as "dueDate", so a stored view or a link keeps working; it is
 * written back under the key.
 *
 * Sort is the DQL expression the list's query orders by; an attribute without one is not
 * sortable (DS10). A filterable attribute is a field of the list's saved views too (D4), its
 * operators those of its type: its conditions compare its filter expression, its sort unless
 * it names another, read within a correlated related row when "within" names one, such as an
 * e-mail of a contact. An attribute is shown by default only when defaultVisible; the rest is
 * what a person can add (DS5). A locked attribute, the one that names the row, cannot be hidden.
 *
 * An attribute of a series is one of a run whose length the list's context decides, such as the
 * months of a report, keyed by their place.
 *
 * @since module API 4.4
 */
final readonly class ListAttribute
{
    public const string KEY = '/^[a-z][a-z0-9_]*(\.[a-z][a-z0-9_]*)*$/';
    /** The keys before the catalogue, kept as aliases (camelCase). */
    private const string ALIAS = '/^[a-z][A-Za-z0-9_.]*$/';

    /** The value of one row; each list types the row it passes, so the attribute cannot type it here. */
    private \Closure $value;

    /** @var (\Closure(array<string, mixed>): bool)|null */
    private ?\Closure $available;

    /** @var (\Closure(array<string, mixed>): bool)|null */
    private ?\Closure $default;

    /**
     * @param string                                      $label      the translation key of its name
     * @param callable                                    $value      the raw value of one row, given the row as the list passes it and the list's context:
     *                                                                a string, int, bool, Money, date, backed enum or null; a datetime in the zone it is shown in
     * @param string|null                                 $sort       the DQL expression the list's query sorts by; null when it cannot
     * @param array<string, string>                       $options    of an enum: the translation key of each value's label, by value
     * @param list<string>                                $aliases    older keys that name the attribute too
     * @param (callable(array<string, mixed>): bool)|null $available  whether the list's context offers the attribute at all
     * @param bool                                        $filterable true makes the attribute a field of the list's filters
     * @param string|null                                 $filter     the DQL expression a condition compares; null compares the sort
     * @param string|null                                 $within     a correlated "<entity> <alias> WHERE <correlation>" the filter reads in, for a value of a related row
     * @param (callable(array<string, mixed>): bool)|null $default    whether the list's context shows a defaultVisible attribute by default, such as the first columns of a file
     * @param bool                                        $series     true makes it one of a run whose length the context decides, such as the months of a report
     */
    public function __construct(
        public string $key,
        public string $label,
        public AttributeType $type,
        callable $value,
        public ?string $sort = null,
        public bool $defaultVisible = false,
        public int $defaultPosition = 0,
        public array $options = [],
        public array $aliases = [],
        public bool $locked = false,
        ?callable $available = null,
        public bool $filterable = false,
        public ?string $filter = null,
        public ?string $within = null,
        ?callable $default = null,
        public bool $series = false,
    ) {
        if (1 !== preg_match(self::KEY, $key)) {
            throw new \InvalidArgumentException(\sprintf('An attribute key is a stable snake_case identifier such as "due_date", not "%s".', $key));
        }
        foreach ($aliases as $alias) {
            if (1 !== preg_match(self::ALIAS, $alias) || $alias === $key) {
                throw new \InvalidArgumentException(\sprintf('An alias of attribute "%s" is an older key such as "dueDate".', $key));
            }
        }
        if ('' === $label) {
            throw new \InvalidArgumentException('An attribute needs a label.');
        }
        if ('' === $sort) {
            throw new \InvalidArgumentException('A sort expression cannot be empty; leave it null for an attribute the server does not sort by.');
        }
        $enum = \in_array($type, [AttributeType::Enum, AttributeType::MultiEnum], true);
        if ($enum !== ([] !== $options)) {
            throw new \InvalidArgumentException(\sprintf('Attribute "%s": an enum lists its values with their labels, and only an enum does.', $key));
        }
        if ('' === $filter || '' === $within) {
            throw new \InvalidArgumentException(\sprintf('Attribute "%s": a filter expression cannot be empty.', $key));
        }
        if ($filterable && null === ($filter ?? $sort)) {
            throw new \InvalidArgumentException(\sprintf('Attribute "%s" is filterable by an expression, its filter or its sort.', $key));
        }
        $this->value = \Closure::fromCallable($value);
        $this->available = null === $available ? null : $available(...);
        $this->default = null === $default ? null : $default(...);
    }

    /**
     * @param array<string, mixed> $context
     */
    public function value(mixed $row, array $context = []): mixed
    {
        return \call_user_func($this->value, $row, $context);
    }

    /**
     * @param array<string, mixed> $context
     */
    public function visibleByDefault(array $context = []): bool
    {
        return $this->defaultVisible && (!$this->default instanceof \Closure || ($this->default)($context));
    }

    /**
     * @param array<string, mixed> $context
     */
    public function available(array $context = []): bool
    {
        return null === $this->available || ($this->available)($context);
    }

    public function sortable(): bool
    {
        return null !== $this->sort;
    }

    /**
     * The DQL expression a filter condition compares; null when the attribute is not filterable.
     */
    public function filterExpression(): ?string
    {
        return $this->filterable ? $this->filter ?? $this->sort : null;
    }
}
