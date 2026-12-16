<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Ui\Contract;

/**
 * How the screens show the column of one list attribute (Foresi\Shared\Contract\View\ListAttribute):
 * its width, a cell of its own, where it shows, the tones of an enum's values and what the
 * list's context calls it. An attribute without one is formatted by its type (spec DS4).
 *
 * @since module API 4.4
 */
final readonly class ColumnLook
{
    private ?\Closure $cell;

    /** @var (\Closure(array<string, mixed>): array{string, string})|null */
    private ?\Closure $named;

    /**
     * @param string                                                       $key          the key of the attribute it shows
     * @param int|null                                                     $defaultWidth in px; null sizes the column to its content
     * @param callable|null                                                $cell         a cell of its own, given the row and the context, as Ui:DataTable reads it; null formats the value by its type
     * @param bool                                                         $phone        false leaves the column out on a phone
     * @param bool                                                         $wide         true shows the column on a wide screen only
     * @param bool                                                         $truncate     true lets the column give way, cut with an ellipsis
     * @param array<string, string>                                        $tones        of an enum: the badge tone of a value (one of Attribute::TONES), by value; the rest is neutral
     * @param (callable(array<string, mixed>): array{string, string})|null $named        what the list's context calls it, and the second line of its header ('' for none); null is its label
     */
    public function __construct(
        public string $key,
        public ?int $defaultWidth = null,
        public int $minWidth = Attribute::MIN_WIDTH,
        ?callable $cell = null,
        public bool $phone = true,
        public bool $wide = false,
        public bool $truncate = false,
        public array $tones = [],
        ?callable $named = null,
    ) {
        $this->cell = null === $cell ? null : \Closure::fromCallable($cell);
        $this->named = null === $named ? null : $named(...);
    }

    public function cell(): ?\Closure
    {
        return $this->cell;
    }

    /**
     * @return (\Closure(array<string, mixed>): array{string, string})|null
     */
    public function named(): ?\Closure
    {
        return $this->named;
    }
}
