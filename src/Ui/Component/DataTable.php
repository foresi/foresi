<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Ui\Component;

use Foresi\Ui\Contract\Opens;
use Symfony\UX\TwigComponent\Attribute\AsTwigComponent;
use Symfony\UX\TwigComponent\Attribute\PostMount;

/**
 * @phpstan-type Cell array{key: string, align: string, numeric: bool, text: string, tone: ?string, title: ?string, link: ?string, opens: string, hint: ?string, phone: bool, wide: bool, truncate: bool, plain: bool, icon: ?string, iconClass: string, links: list<array{text: string, href: string, opens: string}>, avatar: ?array{name: string, seed: string, user: ?string}, badges: list<array{label: string, tone: string}>, flag: ?array{label: string, tone: string, icon: ?string}, flags: list<array{label: string, tone: string}>, edit: ?array<array-key, mixed>, empty: ?string, toggle: ?array{action: string, token: string, pressed: bool, label: string, icon: string, fields: array<string, string>}, figure: ?Figure}
 * @phpstan-type Figure array{text: string, href: ?string, opens: string, label: ?string, badge: ?array{label: string, tone: string}, alert: ?string, none: ?string}
 * @phpstan-type Confirm array{title: string, text: ?string, accept: ?string, cancel: ?string, tone: ?string, overlay: bool}
 * @phpstan-type Action array{label: string, href: string, method: string, confirm: ?Confirm, icon: ?string, plain: bool, dialog: bool, fields: array<string, string>}
 * @phpstan-type RowAlert array{text: string, column: string, href: ?string, action: ?string}
 * @phpstan-type RowView array{id: string, href: ?string, label: string, selected: bool, child: bool, unread: ?bool, cells: list<Cell>, actions: list<Action>, secondary: ?string, alert: ?RowAlert, kind: ?string, group: ?RowGroup}
 * @phpstan-type RowGroup array{key: string, label: string, badge: ?array{label: string, tone: string}}
 * @phpstan-type ColumnView array{key: string, label: string, detail: ?string, align: string, sort: ?string, href: ?string, sortable: bool, phone: bool, wide: bool, truncate: bool, width: ?int, minWidth: int}
 */
#[AsTwigComponent]
final class DataTable
{
    /** Values longer than this get their full text in a title attribute. */
    private const int TITLE_FROM_LENGTH = 24;
    private const array ALIGNS = ['left', 'right', 'center'];
    private const array ROW_HEIGHTS = ['list' => 'h-row-list', 'lines' => 'h-row'];
    /** The narrowest a column is dragged to when it declares no minimum (Attribute::MIN_WIDTH). */
    private const int MIN_WIDTH = 64;
    /** The widest a column is dragged to (WorkingDisplay::MAX_WIDTH). */
    public const int MAX_WIDTH = 1200;
    /** The width of a column of toggles (w-10), which has no grip and keeps it. */
    public const int TOGGLE_WIDTH = 40;
    /**
     * The kinds of rows of a report and how they read: a detail is indented under the row it adds
     * up to and quieter, a subtotal is as indented as the details it closes and strong, a total is strong,
     * and a closing is a strong row on the header's tint.
     */
    public const array KINDS = [
        'detail' => ['head' => 'pl-8 font-normal text-muted', 'cell' => 'text-text', 'surface' => 'bg-white'],
        'subtotal' => ['head' => 'pl-8 font-semibold text-ink', 'cell' => 'font-semibold text-ink', 'surface' => 'bg-white'],
        'total' => ['head' => 'font-semibold text-ink', 'cell' => 'font-semibold text-ink', 'surface' => 'bg-white'],
        'closing' => ['head' => 'font-semibold text-ink', 'cell' => 'font-semibold text-ink', 'surface' => 'bg-head'],
    ];
    /**
     * The share of the room left by the other columns that each truncating column takes, by
     * how many there are. The browser scales the shares down to the room there is.
     */
    private const array SHARES = [1 => 'sm:w-full', 2 => 'sm:w-1/2', 3 => 'sm:w-1/3', 4 => 'sm:w-1/4', 5 => 'sm:w-1/5', 6 => 'sm:w-1/6'];
    /** The colour of the icon of an icon cell, by tone; its text says the same, so colour is never alone. */
    private const array ICON_TONES = ['gray' => 'text-muted', 'green' => 'text-green', 'amber' => 'text-badge-amber-text', 'red' => 'text-badge-red-text'];

    /**
     * @var list<array<string, mixed>> each with a string key and label, optional detail (the second line of its header, such as a month's year), align, sortable, sort (asc|desc), href,
     *                                 phone (false leaves the column out on a phone), wide (true shows the column on a wide
     *                                 screen only, for one of low value) and truncate (true lets a column of long text give
     *                                 way, cut with an ellipsis and its full text in a title, so the table fits its frame;
     *                                 numbers, badges and the actions never give way) and width (px from the sm breakpoint
     *                                 up; a phone keeps its own layout) and minWidth (the narrowest it is dragged to). A list declares its columns in a DataSource
     *                                 provider and passes ListDisplay::table() here.
     */
    public array $columns = [];

    /**
     * @var list<array<string, mixed>> each with cells keyed by column key, optional id, href, plain (the link leaves Turbo), label,
     *                                 opens (sheet, dialog or page: where the row's
     *                                 record opens, docs/design/overlays.md; the sheet by default, a page for a plain row), selected, child (a row under the row before it, such as a subtask: its first cell
     *                                 indented, its text smaller), unread (true marks a row not read yet, as an inbox
     *                                 does: a dot before the first cell, said to a screen reader too, and its link in
     *                                 bold; false keeps the room of the dot and sets the link in normal weight), secondary (the line a phone shows under the first cell), alert (what went wrong
     *                                 with the row: a text, the column key it shows under on a wider screen, and optionally an
     *                                 href and action label of the place that fixes it; a phone shows it as a line of its own
     *                                 under the first cell) and actions, each with a label, href and method, optional
     *                                 confirm, icon (shown in the row, else in its menu), plain and fields (hidden values of
     *                                 a POST). A cell value with "edit" is changed in place: "edit" holds the props of a
     *                                 Ui:InlineEdit (but its id, text and tone, which the cell gives), the rest what it reads as.
     *                                 A cell value with "toggle" is a button that switches something of the row on or off
     *                                 with one POST, such as a star: its action, token, pressed, label (what a press does),
     *                                 icon and optional fields (hidden values).
     *                                 In a report a row has a kind (KINDS) and may belong to a group (its key, label and
     *                                 an optional badge): the rows of one group follow each other under a row that names
     *                                 it. A cell value with "figure" is a number of a report: its text ("" for none, a dash
     *                                 that "none" says in words), an optional href it opens (with opens and label, what the link
     *                                 says beyond its number), a badge before it, and an alert, a red cell and what it warns of in words.
     */
    public array $rows = [];

    /**
     * The totals under their columns: one row per column key, or a list of such rows, one footer row
     * each (a deal's one-off and monthly totals, as Polaris DataTable's totals in its footer).
     *
     * @var array<string, scalar|null>|list<array<string, scalar|null>>|null
     */
    public ?array $totals = null;
    public bool $selectable = false;

    /** Form field name of the row checkboxes, so a surrounding form submits the selected ids. */
    public ?string $selectionName = null;
    public ?string $caption = null;

    /** The CSRF token the POST actions of the rows send. */
    public ?string $actionToken = null;

    /**
     * The table's own kind of rows, not a person's choice: "list" rows, as a list of documents or
     * contacts (layout spec, lists), or "lines", rows a step lower for a table read line by line,
     * such as invoice lines, bank movements or the time report. Their heights are the row tokens
     * of the person's density (Profile, Appearance): 56 and 44 px at normal.
     */
    public string $rowStyle = 'list';

    /**
     * Whether a person drags the columns to the widths they want, from the sm breakpoint up: a list
     * whose view keeps them (WorkingDisplay::WIDTHS), as Airtable, Notion and ABRA Flexi let one do.
     */
    public bool $resizable = false;
    /** The name a resizable table writes its widths to: widths, or reasons[widths] under a list slot (ListSlot). */
    public string $widthsParam = 'widths';

    /**
     * The rows are put in order by hand (My priorities): a grip before each row drags it to
     * another place, as the board's cards and the views of the Settings sheet; the drop posts
     * the row's id and the id of the row it lands before to the url, its __id__ the row's.
     * The rows' Move up and Move down actions do the same without dragging (WCAG 2.5.7).
     *
     * @var array{url: string, token: string, label: string}|null
     */
    public ?array $reorder = null;

    /**
     * Whether the first column names its row, as in a report: its cells are row headers (th scope=row),
     * and it stays in place while the other columns scroll under it.
     */
    public bool $rowHeader = false;

    /** The count of the footer, such as "12 invoices". */
    public ?string $count = null;

    /** The total of the footer, already formatted, such as "Total 12 100,00 Kč". */
    public ?string $total = null;

    /** @var list<ColumnView> */
    private array $columnViews = [];

    /** @var list<RowView> */
    private array $rowViews = [];

    #[PostMount]
    public function validate(): void
    {
        if (!isset(self::ROW_HEIGHTS[$this->rowStyle])) {
            throw new \InvalidArgumentException(\sprintf('Unknown row style "%s", expected one of: %s.', $this->rowStyle, implode(', ', array_keys(self::ROW_HEIGHTS))));
        }
        if ($this->rowHeader && ($this->selectable || null !== $this->reorder)) {
            throw new \InvalidArgumentException('A table whose first column stays in place has no column before it.');
        }
        foreach ($this->columns as $column) {
            $this->columnViews[] = $this->column($column);
        }
        foreach ($this->rows as $row) {
            $this->rowViews[] = $this->row($row);
        }
    }

    /**
     * @return list<ColumnView>
     */
    public function columnViews(): array
    {
        return $this->columnViews;
    }

    /**
     * @return list<RowView>
     */
    public function rowViews(): array
    {
        return $this->rowViews;
    }

    /**
     * The rows as the bodies of the table: those of one group under the row that names it, the
     * rows of none as they come.
     *
     * @return list<array{group: ?RowGroup, rows: list<RowView>}>
     */
    public function bodies(): array
    {
        $bodies = [];
        foreach ($this->rowViews as $row) {
            $last = array_key_last($bodies);
            if (null === $last || ($bodies[$last]['group']['key'] ?? null) !== ($row['group']['key'] ?? null)) {
                $bodies[] = ['group' => $row['group'], 'rows' => [$row]];
            } else {
                $bodies[$last]['rows'][] = $row;
            }
        }

        return $bodies;
    }

    public function hasActions(): bool
    {
        return array_any($this->rowViews, static fn (array $row): bool => [] !== $row['actions']);
    }

    /**
     * The footer rows of totals, each cell under its column and left out with it on a phone or a
     * narrower screen.
     *
     * @return list<list<array{align: string, text: string, phone: bool, wide: bool}>>
     */
    public function totalRows(): array
    {
        if (null === $this->totals || [] === $this->totals) {
            return [];
        }
        /** @var list<array<string, scalar|null>> $rows */
        $rows = array_is_list($this->totals) ? $this->totals : [$this->totals];
        $views = [];
        foreach ($rows as $totals) {
            $cells = [];
            foreach ($this->columnViews as $column) {
                $value = $totals[$column['key']] ?? null;
                $cells[] = ['align' => $column['align'], 'text' => null === $value ? '' : (string) $value, 'phone' => $column['phone'], 'wide' => $column['wide']];
            }
            $views[] = $cells;
        }

        return $views;
    }

    /**
     * The class of a cell edited in the row: its trigger (InlineEdit::TRIGGER, or a compact
     * PersonPicker's) is pulled out by its padding and border, so its value starts where its header does.
     * What holds the trigger is as wide as the trigger less those 14 px, so the trigger may be 14 px
     * wider than it: capped at 100 % it would cut its own text short however wide the column is.
     */
    public function editInset(): string
    {
        return '[&_[data-inline-edit-trigger]]:-mx-[7px] [&_[data-inline-edit-trigger]]:max-w-[calc(100%+14px)] [&_[data-person-picker-trigger]]:-mx-[7px] [&_[data-person-picker-trigger]]:max-w-[calc(100%+14px)]';
    }

    /** The height class of a body row. */
    public function rowHeight(): string
    {
        return self::ROW_HEIGHTS[$this->rowStyle];
    }

    /**
     * The width of a truncating column: an even share of what the columns that keep their
     * width leave. With no width of its own it could not be narrower than its text.
     */
    public function shareClass(): string
    {
        $count = \count(array_filter($this->columnViews, static fn (array $column): bool => $column['truncate']));

        return self::SHARES[min(max($count, 1), \count(self::SHARES))];
    }

    public function alignClass(string $align): string
    {
        return match ($align) {
            'right' => 'text-right',
            'center' => 'text-center',
            default => 'text-left',
        };
    }

    public function ariaSort(?string $sort): string
    {
        return match ($sort) {
            'asc' => 'ascending',
            'desc' => 'descending',
            default => 'none',
        };
    }

    /**
     * @param array<array-key, mixed> $column
     *
     * @return ColumnView
     */
    private function column(array $column): array
    {
        $align = $column['align'] ?? 'left';
        if (!is_string($align) || !in_array($align, self::ALIGNS, true)) {
            throw new \InvalidArgumentException(sprintf('Column align must be one of: %s.', implode(', ', self::ALIGNS)));
        }
        $sortable = true === ($column['sortable'] ?? false);
        $sort = $column['sort'] ?? null;
        if (null !== $sort && !in_array($sort, ['asc', 'desc'], true)) {
            throw new \InvalidArgumentException('Column sort must be "asc", "desc" or null.');
        }
        $href = null;
        if ($sortable) {
            $href = Style::requireString($column, 'href', 'A sortable column');
            Style::href($href);
        }

        return [
            'key' => Style::requireString($column, 'key', 'A column'),
            'label' => Style::requireString($column, 'label', 'A column'),
            'detail' => is_string($column['detail'] ?? null) && '' !== $column['detail'] ? $column['detail'] : null,
            'align' => $align,
            'sort' => $sortable && is_string($sort) ? $sort : null,
            'href' => $href,
            'sortable' => $sortable,
            'phone' => false !== ($column['phone'] ?? true),
            'wide' => true === ($column['wide'] ?? false),
            'truncate' => true === ($column['truncate'] ?? false),
            'width' => $this->width($column['width'] ?? null),
            'minWidth' => is_int($column['minWidth'] ?? null) && $column['minWidth'] > 0 ? $column['minWidth'] : self::MIN_WIDTH,
        ];
    }

    /**
     * The keys of the columns whose every cell is a toggle, such as a star: a narrow column whose
     * header names it to a screen reader alone, as a star column in Gmail or GitHub has no
     * visible heading.
     *
     * @return list<string>
     */
    public function toggleColumns(): array
    {
        if ([] === $this->rowViews) {
            return [];
        }
        $keys = [];
        foreach ($this->columnViews as $index => $column) {
            if (array_all($this->rowViews, static fn (array $row): bool => null !== ($row['cells'][$index]['toggle'] ?? null))) {
                $keys[] = $column['key'];
            }
        }

        return $keys;
    }

    /** Whether a column has a width, so the table sets the widths in a colgroup. */
    public function hasWidths(): bool
    {
        return array_any($this->columnViews, static fn (array $column): bool => null !== $column['width']);
    }

    /**
     * Whether the table lays its columns out at their widths alone (table-layout: fixed): a
     * resizable one whose every column has a width, as dragging one gives them all. A column of
     * toggles (a star) has no grip, so it has no width and keeps its own. Text then gives way to the
     * width instead of the width to the text.
     */
    public function fixed(): bool
    {
        $toggles = $this->toggleColumns();

        return $this->resizable && [] !== $this->columnViews && !array_any($this->columnViews, static fn (array $column): bool => null === $column['width'] && !in_array($column['key'], $toggles, true));
    }

    /**
     * The column of a resizable table that takes the room its frame has beyond the widths, as a
     * spreadsheet's last column does: the last one shown at every width from the sm breakpoint up
     * (a wide column hides below xl) that is not a column of toggles (a star keeps its 40 px), or
     * the last of all when there is none. It is never narrower
     * than its own width; the others keep theirs exactly, so a dragged edge follows the pointer.
     */
    public function stretchKey(): ?string
    {
        if (!$this->resizable || [] === $this->columnViews) {
            return null;
        }
        $toggles = $this->toggleColumns();
        $shown = array_values(array_filter($this->columnViews, static fn (array $column): bool => !$column['wide'] && !in_array($column['key'], $toggles, true)));
        $columns = [] === $shown ? $this->columnViews : $shown;

        return $columns[\count($columns) - 1]['key'];
    }

    /**
     * The width of a fixed table in px: its columns', the checkbox's and the room the actions
     * need. It is never narrower than its frame. A fixed table's only columns without a width are
     * columns of toggles (see fixed()), and each takes TOGGLE_WIDTH.
     */
    public function fixedWidth(): int
    {
        $sum = array_sum(array_map(static fn (array $column): int => $column['width'] ?? self::TOGGLE_WIDTH, $this->columnViews));

        return $sum + ($this->selectable ? 48 : 0) + ($this->hasActions() ? 48 : 0);
    }

    private function width(mixed $width): ?int
    {
        if (null === $width) {
            return null;
        }
        if (!is_int($width) || $width < 1) {
            throw new \InvalidArgumentException('A column width is a positive number of px.');
        }

        return $width;
    }

    /**
     * @param array<array-key, mixed> $row
     *
     * @return RowView
     */
    private function row(array $row): array
    {
        $cells = $row['cells'] ?? null;
        if (!is_array($cells)) {
            throw new \InvalidArgumentException('A row needs a "cells" array.');
        }
        $id = isset($row['id']) && is_scalar($row['id']) ? (string) $row['id'] : '';
        if ($this->selectable && '' === $id) {
            throw new \InvalidArgumentException('Rows of a selectable table need an id.');
        }
        $href = isset($row['href']) && is_string($row['href']) ? $row['href'] : null;
        Style::href($href);
        $plain = true === ($row['plain'] ?? false);
        // A row opens its record in the side sheet over the list unless it says otherwise; a plain
        // row leaves Turbo, so it is a page (docs/design/overlays.md).
        $opens = $row['opens'] ?? ($plain ? Opens::PAGE : Opens::SHEET);
        if (!in_array($opens, Opens::ALL, true)) {
            throw new \InvalidArgumentException(sprintf('A row opens as one of: %s.', implode(', ', Opens::ALL)));
        }
        if ($plain && Opens::PAGE !== $opens) {
            throw new \InvalidArgumentException('A plain row leaves Turbo, so it opens as a page.');
        }

        $views = [];
        $first = true;
        foreach ($this->columnViews as $column) {
            $views[] = $this->cell($column, $cells[$column['key']] ?? null, $first && null !== $href ? $href : null, $plain, $opens);
            $first = false;
        }
        $label = isset($row['label']) && is_string($row['label']) ? $row['label'] : ($views[0]['text'] ?? $id);

        $actions = $row['actions'] ?? [];
        if (!is_array($actions)) {
            throw new \InvalidArgumentException('Row actions must be a list.');
        }
        $secondary = $row['secondary'] ?? null;
        $kind = $row['kind'] ?? null;
        if (null !== $kind && (!is_string($kind) || !isset(self::KINDS[$kind]))) {
            throw new \InvalidArgumentException(sprintf('The kind of a row is one of: %s.', implode(', ', array_keys(self::KINDS))));
        }

        return [
            'id' => $id,
            'href' => $href,
            'label' => $label,
            'selected' => true === ($row['selected'] ?? false),
            'child' => true === ($row['child'] ?? false),
            'unread' => isset($row['unread']) ? true === $row['unread'] : null,
            'cells' => $views,
            'actions' => array_values(array_map($this->action(...), $actions)),
            'secondary' => is_string($secondary) && '' !== $secondary ? $secondary : null,
            'alert' => $this->alert($row['alert'] ?? null),
            'kind' => $kind,
            'group' => $this->group($row['group'] ?? null),
        ];
    }

    /**
     * @return RowGroup|null
     */
    private function group(mixed $group): ?array
    {
        if (null === $group) {
            return null;
        }
        if (!is_array($group)) {
            throw new \InvalidArgumentException('The group of a row must be an array.');
        }
        $badge = $group['badge'] ?? null;

        return [
            'key' => Style::requireString($group, 'key', 'A row group'),
            'label' => Style::requireString($group, 'label', 'A row group'),
            'badge' => null === $badge ? null : Style::badge($badge, 'The badge of a row group'),
        ];
    }

    /**
     * @param array<array-key, mixed> $value
     *
     * @return Figure
     */
    private function figure(array $value): array
    {
        $text = $value['figure'] ?? null;
        if (!is_string($text)) {
            throw new \InvalidArgumentException('A figure of a cell is a text, empty for none.');
        }
        $optional = static fn (string $key): ?string => isset($value[$key]) && is_string($value[$key]) && '' !== $value[$key] ? $value[$key] : null;
        $href = $optional('href');
        Style::href($href);
        $opens = $value['opens'] ?? Opens::SHEET;
        if (!in_array($opens, Opens::ALL, true)) {
            throw new \InvalidArgumentException(sprintf('A figure opens as one of: %s.', implode(', ', Opens::ALL)));
        }
        $badge = $value['badge'] ?? null;

        return [
            'text' => $text,
            'href' => $href,
            'opens' => $opens,
            'label' => $optional('label'),
            'badge' => null === $badge ? null : Style::badge($badge, 'The badge of a figure'),
            'alert' => $optional('alert'),
            'none' => $optional('none'),
        ];
    }

    /**
     * @return RowAlert|null
     */
    private function alert(mixed $alert): ?array
    {
        if (null === $alert) {
            return null;
        }
        if (!is_array($alert)) {
            throw new \InvalidArgumentException('A row alert must be an array.');
        }
        $text = isset($alert['text']) && is_string($alert['text']) && '' !== $alert['text'] ? $alert['text'] : throw new \InvalidArgumentException('A row alert needs a text.');
        $column = isset($alert['column']) && is_string($alert['column']) ? $alert['column'] : throw new \InvalidArgumentException('A row alert needs the column it shows under.');
        if (!in_array($column, array_column($this->columnViews, 'key'), true)) {
            throw new \InvalidArgumentException('A row alert shows under a column of the table.');
        }
        $href = isset($alert['href']) && is_string($alert['href']) ? $alert['href'] : null;
        Style::href($href);
        $action = isset($alert['action']) && is_string($alert['action']) && '' !== $alert['action'] ? $alert['action'] : null;
        if ((null === $href) !== (null === $action)) {
            throw new \InvalidArgumentException('A row alert has both an href and an action label, or neither.');
        }

        return ['text' => $text, 'column' => $column, 'href' => $href, 'action' => $action];
    }

    /**
     * @return Action
     */
    private function action(mixed $action): array
    {
        if (!is_array($action)) {
            throw new \InvalidArgumentException('A row action must be an array.');
        }
        $method = $action['method'] ?? 'GET';
        if ('GET' !== $method && 'POST' !== $method) {
            throw new \InvalidArgumentException('A row action goes by GET or POST.');
        }
        $href = Style::requireString($action, 'href', 'A row action');
        Style::href($href);
        $icon = isset($action['icon']) && is_string($action['icon']) ? $action['icon'] : null;
        Style::icon($icon);
        $fields = [];
        foreach (is_array($action['fields'] ?? null) ? $action['fields'] : [] as $name => $value) {
            if (is_scalar($value)) {
                $fields[(string) $name] = (string) $value;
            }
        }

        return [
            'label' => Style::requireString($action, 'label', 'A row action'),
            'href' => $href,
            'method' => $method,
            'confirm' => $this->confirm($action['confirm'] ?? null),
            'icon' => $icon,
            'plain' => true === ($action['plain'] ?? false),
            'dialog' => 'GET' === $method && true === ($action['dialog'] ?? false),
            'fields' => $fields,
        ];
    }

    /**
     * A confirmation is the question alone, or the question with its consequence,
     * the labels of the two answers and the danger tone. A table shown in an
     * overlay (a record in the sheet) sets overlay: its host posts the form
     * itself, so the question is asked by confirm-submit.
     *
     * @return Confirm|null
     */
    private function confirm(mixed $confirm): ?array
    {
        if (null === $confirm) {
            return null;
        }
        if (is_string($confirm)) {
            $confirm = ['title' => $confirm];
        }
        if (!is_array($confirm)) {
            throw new \InvalidArgumentException('A confirmation is a question or an array with a title.');
        }
        $optional = static fn (string $key): ?string => isset($confirm[$key]) && is_string($confirm[$key]) && '' !== $confirm[$key] ? $confirm[$key] : null;

        return [
            'title' => Style::requireString($confirm, 'title', 'A confirmation'),
            'text' => $optional('text'),
            'accept' => $optional('accept'),
            'cancel' => $optional('cancel'),
            'tone' => $optional('tone'),
            'overlay' => true === ($confirm['overlay'] ?? false),
        ];
    }

    /**
     * @param ColumnView $column
     *
     * @return Cell
     */
    private function cell(array $column, mixed $value, ?string $link, bool $plain, string $opens = Opens::PAGE): array
    {
        $tone = null;
        $hint = null;
        $icon = null;
        $iconClass = '';
        $links = [];
        $avatar = null;
        $badges = [];
        $flag = null;
        $flags = [];
        $edit = null;
        $toggle = null;
        $figure = null;
        if (is_array($value) && array_key_exists('figure', $value)) {
            $figure = $this->figure($value);
            $value = $figure['text'];
        }
        if (is_array($value) && isset($value['toggle'])) {
            $toggle = $this->toggle($value['toggle']);
            $value = null;
        }
        if (is_array($value) && isset($value['edit'])) {
            // The value changed in place (Ui:InlineEdit): its props, and what it reads as without them.
            $edit = is_array($value['edit']) ? $value['edit'] : throw new \InvalidArgumentException('An edit of a cell must be the props of a Ui:InlineEdit.');
            unset($value['edit']);
            $value = [] === $value ? null : (array_keys($value) === ['text'] ? $value['text'] : $value);
        }
        $empty = null;
        if (is_array($value) && array_key_exists('empty', $value)) {
            // No value, said in words of its own where the general "Not set" would mislead, such as "No response".
            $empty = is_string($value['empty']) && '' !== $value['empty'] ? $value['empty'] : throw new \InvalidArgumentException('An empty cell label must be a non-empty string.');
            $value = null;
        }
        if (is_array($value) && isset($value['flag'])) {
            // A text with a badge after it that marks the row, such as a private task.
            $text = isset($value['text']) && is_string($value['text']) && '' !== $value['text'] ? $value['text'] : throw new \InvalidArgumentException('A flagged cell needs a text.');
            $flagIcon = is_array($value['flag']) && isset($value['flag']['icon']) && is_string($value['flag']['icon']) ? $value['flag']['icon'] : null;
            Style::icon($flagIcon);
            $flag = Style::badge($value['flag'], 'A table cell flag') + ['icon' => $flagIcon];
        } elseif (is_array($value) && isset($value['flags'])) {
            // A text with badges after it that other modules add to the row, such as what a line of an invoice rebills.
            $text = isset($value['text']) && is_string($value['text']) && '' !== $value['text'] ? $value['text'] : throw new \InvalidArgumentException('A flagged cell needs a text.');
            $flags = $this->badges($value['flags']);
        } elseif (is_array($value) && isset($value['badges'])) {
            // Several badges in one cell, such as the labels of a task.
            $badges = $this->badges($value['badges']);
            $text = implode(', ', array_column($badges, 'label'));
        } elseif (is_array($value) && isset($value['avatar'])) {
            // A person: the Ui:Avatar, coloured by a stable seed such as the user id, before the name;
            // with "user" the photo of that user when they have one.
            $seed = is_string($value['avatar']) ? $value['avatar'] : throw new \InvalidArgumentException('An avatar seed must be a string.');
            $text = isset($value['text']) && is_string($value['text']) && '' !== $value['text'] ? $value['text'] : throw new \InvalidArgumentException('An avatar cell needs a name.');
            $user = $value['user'] ?? null;
            $avatar = ['name' => $text, 'seed' => $seed, 'user' => null === $user || is_string($user) ? $user : throw new \InvalidArgumentException('An avatar user must be a user id.')];
        } elseif (is_array($value) && isset($value['links'])) {
            // Several links in one cell, such as the invoices a payment paid; plain leaves Turbo.
            $links = $this->links($value['links']);
            $plain = true === ($value['plain'] ?? false);
            $text = implode(', ', array_column($links, 'text'));
        } elseif (is_array($value) && isset($value['icon'])) {
            // A label with an icon in front and its explanation as a tooltip, such as how an invoice was sent.
            $icon = is_string($value['icon']) ? $value['icon'] : throw new \InvalidArgumentException('A cell icon must be a string.');
            Style::icon($icon);
            $iconTone = $value['tone'] ?? 'gray';
            $iconClass = is_string($iconTone) && isset(self::ICON_TONES[$iconTone]) ? self::ICON_TONES[$iconTone] : throw new \InvalidArgumentException('Unknown icon tone.');
            $text = isset($value['text']) && is_string($value['text']) && '' !== $value['text'] ? $value['text'] : throw new \InvalidArgumentException('An icon cell needs a text.');
            $hint = isset($value['hint']) && is_string($value['hint']) ? $value['hint'] : null;
        } elseif (is_array($value)) {
            $badge = Style::badge($value + ['label' => $value['text'] ?? null], 'A table cell');
            $tone = $badge['tone'];
            $text = $badge['label'];
            $hint = isset($value['hint']) && is_string($value['hint']) ? $value['hint'] : null;
        } elseif (null === $value) {
            $text = '';
        } elseif (is_scalar($value)) {
            $text = (string) $value;
        } else {
            throw new \InvalidArgumentException('A cell value must be a scalar, null or an array with text and tone.');
        }

        return [
            'key' => $column['key'],
            'align' => $column['align'],
            'numeric' => 'right' === $column['align'],
            'text' => $text,
            'tone' => $tone,
            // A truncating column can be cut short at any length, so its text is always in a title.
            'title' => null === $icon && ($column['truncate'] ? '' !== $text : mb_strlen($text) > self::TITLE_FROM_LENGTH) ? $text : null,
            'link' => $link,
            'opens' => $opens,
            'hint' => $hint,
            'phone' => $column['phone'],
            'wide' => $column['wide'],
            'truncate' => $column['truncate'],
            'plain' => $plain,
            'icon' => $icon,
            'iconClass' => $iconClass,
            'links' => $links,
            'avatar' => $avatar,
            'badges' => $badges,
            'flag' => $flag,
            'flags' => $flags,
            'edit' => $edit,
            'empty' => $empty,
            'toggle' => $toggle,
            'figure' => $figure,
        ];
    }

    /**
     * @return array{action: string, token: string, pressed: bool, label: string, icon: string, fields: array<string, string>}
     */
    private function toggle(mixed $toggle): array
    {
        if (!is_array($toggle) || !isset($toggle['action'], $toggle['token'], $toggle['label']) || !is_string($toggle['action']) || !is_string($toggle['token']) || !is_string($toggle['label'])) {
            throw new \InvalidArgumentException('A toggle of a cell needs an action, a token and a label.');
        }
        Style::href($toggle['action']);
        $icon = $toggle['icon'] ?? 'star';
        if (!is_string($icon)) {
            throw new \InvalidArgumentException('A toggle icon must be a string.');
        }
        Style::icon($icon);
        $fields = [];
        foreach (is_array($toggle['fields'] ?? null) ? $toggle['fields'] : [] as $name => $field) {
            if (is_string($name) && is_string($field)) {
                $fields[$name] = $field;
            }
        }

        return ['action' => $toggle['action'], 'token' => $toggle['token'], 'pressed' => true === ($toggle['pressed'] ?? false), 'label' => $toggle['label'], 'icon' => $icon, 'fields' => $fields];
    }

    /**
     * @return list<array{label: string, tone: string}>
     */
    private function badges(mixed $badges): array
    {
        if (!is_array($badges) || [] === $badges) {
            throw new \InvalidArgumentException('A badges cell needs a list of badges.');
        }

        return array_values(array_map(static fn (mixed $badge): array => Style::badge($badge, 'A badge of a cell'), $badges));
    }

    /**
     * @return list<array{text: string, href: string, opens: string}>
     */
    private function links(mixed $links): array
    {
        if (!is_array($links) || [] === $links) {
            throw new \InvalidArgumentException('A links cell needs a list of links.');
        }
        $views = [];
        foreach ($links as $link) {
            if (!is_array($link)) {
                throw new \InvalidArgumentException('A link of a cell must be an array.');
            }
            $href = Style::requireString($link, 'href', 'A link of a cell');
            Style::href($href);
            // A chip opens its record where it says (sheet, dialog or page, the default), as a row does.
            $opens = $link['opens'] ?? Opens::PAGE;
            if (!in_array($opens, Opens::ALL, true)) {
                throw new \InvalidArgumentException(sprintf('A link of a cell opens as one of: %s.', implode(', ', Opens::ALL)));
            }
            $views[] = ['text' => Style::requireString($link, 'text', 'A link of a cell'), 'href' => $href, 'opens' => $opens];
        }

        return $views;
    }
}
