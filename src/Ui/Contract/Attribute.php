<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Ui\Contract;

use Foresi\Shared\Contract\View\ListAttribute;
use Foresi\Shared\Domain\View\AttributeType;

/**
 * One attribute of a data source (DataSource, spec DS1): what a list can show of each of its
 * rows, such as the due date of an invoice. The list's columns are derived from the attributes:
 * the screens format the value by its type (DS4), unless the attribute renders a cell of its own,
 * such as a status badge.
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
 * e-mail of a contact. An enum may give a value a badge tone, neutral unless it does. An attribute is shown by default only when defaultVisible; the rest is what
 * a person can add (DS5). A locked attribute, the one that names the row, cannot be hidden.
 *
 * An attribute of a series is one of a run whose length the list's context decides, such as the
 * months of a report: the first, the second and so on, named by the context ("November",
 * "2026") and keyed by their place. A display that keeps some of the run shows the rest too,
 * unless it keeps them hidden, so a longer range or the next month is never left out of a view
 * saved on a shorter one.
 */
final readonly class Attribute
{
    public const int MIN_WIDTH = 64;
    public const string KEY = '/^[a-z][a-z0-9_]*(\.[a-z][a-z0-9_]*)*$/';
    /** The tone of an enum's value that names none: Ui:Badge's neutral gray. */
    public const string NEUTRAL = 'gray';
    /** The tones an enum's value may take besides the neutral one, as Ui:Badge shows them. */
    public const array TONES = ['gray', 'green', 'amber', 'red'];
    /** The column keys before the catalogue, kept as aliases (camelCase). */
    private const string ALIAS = '/^[a-z][A-Za-z0-9_.]*$/';

    /** The value of one row; each list types the row it passes, so the attribute cannot type it here. */
    private \Closure $value;

    private ?\Closure $cell;

    /** @var (\Closure(array<string, mixed>): bool)|null */
    private ?\Closure $available;

    /** @var (\Closure(array<string, mixed>): bool)|null */
    private ?\Closure $default;

    /** @var (\Closure(array<string, mixed>): array{string, string})|null */
    private ?\Closure $named;

    /**
     * @param string                                                       $label        the translation key of its name
     * @param callable                                                     $value        the raw value of one row, given the row as the list passes it and the list's context:
     *                                                                                   a string, int, bool, Money, date, backed enum or null; a datetime in the zone it is shown in
     * @param string|null                                                  $sort         the DQL expression the list's query sorts by; null when it cannot
     * @param int|null                                                     $defaultWidth in px; null sizes the column to its content
     * @param array<string, string>                                        $options      of an enum: the translation key of each value's label, by value
     * @param callable|null                                                $cell         a cell of its own, given the row and the context, as Ui:DataTable reads it; null formats the value by its type
     * @param list<string>                                                 $aliases      older keys that name the attribute too
     * @param bool                                                         $phone        false leaves the column out on a phone
     * @param bool                                                         $wide         true shows the column on a wide screen only
     * @param bool                                                         $truncate     true lets the column give way, cut with an ellipsis
     * @param (callable(array<string, mixed>): bool)|null                  $available    whether the list's context offers the attribute at all
     * @param bool                                                         $filterable   true makes the attribute a field of the list's filters
     * @param string|null                                                  $filter       the DQL expression a condition compares; null compares the sort
     * @param string|null                                                  $within       a correlated "<entity> <alias> WHERE <correlation>" the filter reads in, for a value of a related row
     * @param array<string, string>                                        $tones        of an enum: the badge tone of a value (one of TONES), by value; the rest is neutral
     * @param (callable(array<string, mixed>): bool)|null                  $default      whether the list's context shows a defaultVisible attribute by default, such as the first columns of a file
     * @param bool                                                         $series       true makes it one of a run whose length the context decides, such as the months of a report
     * @param (callable(array<string, mixed>): array{string, string})|null $named        what the list's context calls it, and the second line of its header ('' for none); null is its label
     */
    public function __construct(
        public string $key,
        public string $label,
        public AttributeType $type,
        callable $value,
        public ?string $sort = null,
        public bool $defaultVisible = false,
        public int $defaultPosition = 0,
        public ?int $defaultWidth = null,
        public int $minWidth = self::MIN_WIDTH,
        public array $options = [],
        ?callable $cell = null,
        public array $aliases = [],
        public bool $locked = false,
        public bool $phone = true,
        public bool $wide = false,
        public bool $truncate = false,
        ?callable $available = null,
        public bool $filterable = false,
        public ?string $filter = null,
        public ?string $within = null,
        public array $tones = [],
        ?callable $default = null,
        public bool $series = false,
        ?callable $named = null,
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
        if ($minWidth < 1) {
            throw new \InvalidArgumentException('A column is at least 1 px wide.');
        }
        if (null !== $defaultWidth && $defaultWidth < $minWidth) {
            throw new \InvalidArgumentException(\sprintf('The default width of attribute "%s" is below its minimum width.', $key));
        }
        if ('' === $sort) {
            throw new \InvalidArgumentException('A sort expression cannot be empty; leave it null for an attribute the server does not sort by.');
        }
        $enum = \in_array($type, [AttributeType::Enum, AttributeType::MultiEnum], true);
        if ($enum !== ([] !== $options)) {
            throw new \InvalidArgumentException(\sprintf('Attribute "%s": an enum lists its values with their labels, and only an enum does.', $key));
        }
        if ([] !== array_diff_key($tones, $options) || [] !== array_diff($tones, self::TONES)) {
            throw new \InvalidArgumentException(\sprintf('Attribute "%s": a tone is one of %s, of a value of the enum.', $key, implode(', ', self::TONES)));
        }
        if ('' === $filter || '' === $within) {
            throw new \InvalidArgumentException(\sprintf('Attribute "%s": a filter expression cannot be empty.', $key));
        }
        if ($filterable && null === ($filter ?? $sort)) {
            throw new \InvalidArgumentException(\sprintf('Attribute "%s" is filterable by an expression, its filter or its sort.', $key));
        }
        $this->value = \Closure::fromCallable($value);
        $this->cell = null === $cell ? null : \Closure::fromCallable($cell);
        $this->available = null === $available ? null : $available(...);
        $this->default = null === $default ? null : $default(...);
        $this->named = null === $named ? null : $named(...);
    }

    /**
     * The column of a list attribute, as it looks on the screens: by its type, unless a
     * module presents it otherwise.
     */
    public static function of(ListAttribute $data, ?ColumnLook $look = null): self
    {
        return new self(
            $data->key,
            $data->label,
            $data->type,
            $data->value(...),
            $data->sort,
            $data->defaultVisible,
            $data->defaultPosition,
            $look?->defaultWidth,
            $look->minWidth ?? self::MIN_WIDTH,
            $data->options,
            $look?->cell(),
            $data->aliases,
            $data->locked,
            $look->phone ?? true,
            $look->wide ?? false,
            $look->truncate ?? false,
            $data->available(...),
            $data->filterable,
            $data->filter,
            $data->within,
            $look->tones ?? [],
            $data->visibleByDefault(...),
            $data->series,
            $look?->named(),
        );
    }

    /**
     * The data of the attribute, without how its column looks, as the lists know it with or
     * without the screens.
     */
    public function data(): ListAttribute
    {
        return new ListAttribute(
            $this->key,
            $this->label,
            $this->type,
            $this->value,
            $this->sort,
            $this->defaultVisible,
            $this->defaultPosition,
            $this->options,
            $this->aliases,
            $this->locked,
            $this->available,
            $this->filterable,
            $this->filter,
            $this->within,
            $this->default,
            $this->series,
        );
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

    public function hasCell(): bool
    {
        return $this->cell instanceof \Closure;
    }

    /**
     * The cell of its own, if it has one (hasCell()); null otherwise.
     *
     * @param array<string, mixed> $context
     */
    public function cell(mixed $row, array $context = []): mixed
    {
        return $this->cell instanceof \Closure ? \call_user_func($this->cell, $row, $context) : null;
    }

    /**
     * @param array<string, mixed> $context
     */
    public function available(array $context = []): bool
    {
        return null === $this->available || ($this->available)($context);
    }

    /**
     * What the list's context calls it and the second line of its header ('' for none), or null
     * for its label.
     *
     * @param array<string, mixed> $context
     *
     * @return array{string, string}|null
     */
    public function named(array $context = []): ?array
    {
        return $this->named instanceof \Closure ? ($this->named)($context) : null;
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

    /**
     * The badge tone of an enum's value: its own, or neutral.
     */
    public function tone(string $value): string
    {
        return $this->tones[$value] ?? self::NEUTRAL;
    }
}
