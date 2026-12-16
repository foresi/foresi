<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Margin\Integration\Ui\Screen;

use Foresi\Margin\Application\CostSources;
use Foresi\Margin\Application\KnownGap;
use Foresi\Margin\Application\MarginCellItem;
use Foresi\Margin\Application\MarginCellView;
use Foresi\Margin\Application\MarginFigures;
use Foresi\Margin\Application\MarginRowView;
use Foresi\Margin\Application\MarginTableView;
use Foresi\Margin\Application\UnrebilledOccurrence;
use Foresi\Margin\Application\View\MarginClientLists;
use Foresi\Margin\Contract\CostDocument;
use Foresi\Margin\Infrastructure\Column\MarginLine;
use Foresi\Margin\Integration\Ui\Controller\MarginPageController;
use Foresi\Shared\Application\Format\MoneyText;
use Foresi\Shared\Domain\Money;
use Symfony\Component\Routing\Exception\InvalidParameterException;
use Symfony\Component\Routing\Exception\RouteNotFoundException;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Translation\LocaleSwitcher;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * What the Margin page shows of a MarginTable and of a MarginCell: the months
 * as columns, per client the revenue, the costs and the margin as rows, then
 * the firm's own use and what nobody has claimed, and the figures in CZK. The
 * page asks MarginTable and MarginCell directly, so the screen, the REST
 * endpoints and the MCP tools read one table. This class only names, formats
 * and links.
 */
final readonly class MarginScreen
{
    /** The assignment of one document, a dialog of the Purchasing integration (the route exists only when Purchasing is installed). */
    private const string ASSIGN_ROUTE = 'app_margin_assign';

    public function __construct(
        private MoneyText $money,
        private CostSources $sources,
        private LocaleSwitcher $locales,
        private TranslatorInterface $translator,
        private UrlGeneratorInterface $urls,
    ) {
    }

    /**
     * @return array{range: string, gaps: ?array{text: string, documents: list<array{label: string, href: ?string}>}}
     */
    public function table(MarginTableView $table): array
    {
        return [
            'range' => $this->monthLabel($table->from).' – '.$this->monthLabel($table->to),
            'gaps' => $this->gaps($table->knownGaps),
        ];
    }

    /**
     * Every line of the table in its order; none when no row has a figure, Unassigned included:
     * a cost nobody claimed always shows the table.
     *
     * @return list<MarginLine>
     */
    public function lines(MarginTableView $table): array
    {
        if (array_all($table->rows, fn (MarginRowView $row): bool => !$this->isClient($row->key) && $row->total->isEmpty())) {
            return [];
        }
        $lines = [];
        foreach ($table->rows as $row) {
            $figures = array_map(static fn (string $month): MarginFigures => $row->cells[$month] ?? MarginFigures::none(), $table->months);
            // Costs are all a row of the firm's own use or of unassigned has, so it has no revenue and no margin line.
            foreach ($this->isClient($row->key) ? MarginClientLists::LINES : [MarginClientLists::COSTS] as $line) {
                $lines[] = new MarginLine($row->key, $row->kind, $this->rowLabel($row->key, $row->name), $line, $table->months, $figures, $row->total);
            }
        }

        return $lines;
    }

    /**
     * The lines a filter kept with their totals after them, which add up the rows kept: a line a
     * filter takes off has no total, and a row it takes off is in none.
     *
     * @param list<MarginLine> $kept
     *
     * @return list<MarginLine>
     */
    public function withTotals(array $kept, bool $all): array
    {
        if ([] === $kept) {
            return [];
        }
        // Each line of a row carries the figures of the whole row, so one line a row is added up.
        $rows = array_values(array_column($kept, null, 'key'));
        $months = $kept[0]->months;
        $figures = array_map(static fn (int $index): MarginFigures => array_reduce($rows, static fn (MarginFigures $sum, MarginLine $row): MarginFigures => $sum->plus($row->figures[$index]), MarginFigures::none()), array_keys($months));
        $total = array_reduce($rows, static fn (MarginFigures $sum, MarginLine $row): MarginFigures => $sum->plus($row->total), MarginFigures::none());
        $label = $this->trans($all ? 'margin.table.all' : 'margin.table.shown');
        $shown = array_column($kept, 'line');
        foreach (MarginClientLists::LINES as $line) {
            if (\in_array($line, $shown, true)) {
                $kept[] = new MarginLine(MarginLine::TOTAL, MarginLine::TOTAL, $label, $line, $months, $figures, $total);
            }
        }

        return $kept;
    }

    /**
     * A row of Ui:DataTable without its cells: the line under the client, the margin closing it.
     *
     * @return array{id: string, kind: string, group: array{key: string, label: string, badge?: array{label: string}}}
     */
    public function row(MarginLine $line, int $unassignedDocuments): array
    {
        $badge = MarginRowView::UNASSIGNED === $line->key && $unassignedDocuments > 0 ? ['badge' => ['label' => $this->trans('margin.table.unassigned_documents', ['count' => $unassignedDocuments])]] : [];

        return [
            'id' => $line->id(),
            'kind' => MarginClientLists::MARGIN === $line->line ? 'subtotal' : 'detail',
            'group' => ['key' => $line->key, 'label' => $line->label] + $badge,
        ];
    }

    /**
     * The figure of one month. The revenue and the costs open what stands behind them; the margin is
     * their difference and says nothing more, as the totals. A cost that was paid and not rebilled is
     * behind the costs of its client too, even when the client bears no other.
     *
     * @return array<string, mixed>
     */
    public function figure(MarginLine $line, int $index): array
    {
        $figures = $line->figures[$index];
        $amount = $this->amount($line->amount($figures));
        $unrebilled = MarginClientLists::COSTS === $line->line && MarginLine::TOTAL !== $line->key ? $figures->unrebilled : 0;
        $none = $this->trans('margin.table.none');
        $cell = ['figure' => $amount, 'none' => $none];
        if ($unrebilled > 0) {
            // A neutral note, not an alarm: the cost may be rebilled later.
            $cell['badge'] = ['label' => $this->trans('margin.table.unrebilled', ['count' => $unrebilled])];
        }
        if (MarginLine::TOTAL === $line->key || MarginClientLists::MARGIN === $line->line || ('' === $amount && 0 === $unrebilled)) {
            return $cell;
        }
        $month = $line->months[$index];

        return $cell + [
            'href' => $this->cellUrl($line->key, $month),
            // A link that reads as a bare number says whose, which month and which line.
            'label' => $this->trans('margin.table.cell', ['row' => $line->label, 'month' => $this->monthLabel($month), 'line' => $this->lineLabel($line->line), 'amount' => '' === $amount ? $none : $amount]),
        ];
    }

    /**
     * The figure of the whole range.
     *
     * @return array{figure: string, none: string}
     */
    public function totalFigure(MarginLine $line): array
    {
        return ['figure' => $this->amount($line->amount($line->total)), 'none' => $this->trans('margin.table.none')];
    }

    public function lineLabel(string $line): string
    {
        return $this->trans('margin.table.line.'.$line);
    }

    /**
     * @return array{
     *     title: string,
     *     month: string,
     *     unassigned: bool,
     *     revenue: array{items: list<array<string, mixed>>, total: string},
     *     costs: array{items: list<array<string, mixed>>, total: string},
     *     margin: string,
     *     unrebilled: list<array{item: string, itemHref: ?string, day: string, templateHref: ?string}>,
     *     showRevenue: bool
     * }
     */
    public function cell(MarginCellView $cell): array
    {
        $unassigned = MarginRowView::UNASSIGNED === $cell->row;

        return [
            'title' => $this->rowLabel($cell->row, $cell->name).' · '.$this->monthLabel($cell->month),
            'month' => $cell->month,
            'unassigned' => $unassigned,
            'revenue' => ['items' => array_map($this->item(...), $cell->revenue), 'total' => $this->amount($cell->figures->revenue)],
            'costs' => ['items' => array_map(fn (MarginCellItem $item): array => $this->item($item, $unassigned), $cell->costs), 'total' => $this->amount($cell->figures->costs)],
            'margin' => $this->amount($cell->figures->margin),
            'unrebilled' => array_map(fn (UnrebilledOccurrence $occurrence): array => [
                'item' => $occurrence->itemName,
                'itemHref' => $occurrence->itemUrl,
                'day' => $occurrence->occurrenceOn->format('Y-m-d'),
                'templateHref' => $occurrence->templateUrl,
            ], $cell->unrebilled),
            // Only a client earns revenue; the firm's own use and unassigned are costs alone.
            'showRevenue' => $this->isClient($cell->row),
        ];
    }

    /**
     * The first and the last month of a range as the page writes them: "Sep 2026".
     */
    public function monthLabel(string $month): string
    {
        $day = new \DateTimeImmutable($month.'-01', new \DateTimeZone('UTC'));
        $locale = $this->locales->getLocale();
        $pattern = new \IntlDatePatternGenerator($locale)->getBestPattern('yMMM');
        $text = new \IntlDateFormatter($locale, \IntlDateFormatter::NONE, \IntlDateFormatter::NONE, 'UTC', null, false === $pattern ? 'MMM y' : $pattern)->format($day);

        return false === $text ? $month : $text;
    }

    /**
     * The URL of the sheet over one cell.
     */
    public function cellUrl(string $row, string $month): string
    {
        return $this->urls->generate(MarginPageController::CELL_ROUTE, ['row' => $row, 'month' => $month]);
    }

    private function isClient(string $key): bool
    {
        return str_starts_with($key, MarginRowView::CLIENT_PREFIX);
    }

    private function rowLabel(string $key, ?string $name): string
    {
        return match ($key) {
            MarginRowView::OWN => $this->trans('margin.screen.own'),
            MarginRowView::UNASSIGNED => $this->trans('margin.table.unassigned'),
            default => MarginRowView::labelOf($key, $name),
        };
    }

    /**
     * Whole crowns and hellers without the unit: every figure of the page is CZK, and the page says so once. Zero is empty.
     */
    private function amount(Money $money): string
    {
        return $money->isZero() ? '' : $this->money->grouped($money);
    }

    /**
     * @param list<KnownGap> $gaps
     *
     * @return ?array{text: string, documents: list<array{label: string, href: ?string}>}
     */
    private function gaps(array $gaps): ?array
    {
        $documents = [];
        foreach ($gaps as $gap) {
            foreach ($gap->documentIds as $id) {
                $document = $this->sources->document($id);
                $documents[] = ['label' => $document instanceof CostDocument ? $document->label : $id, 'href' => $document instanceof CostDocument ? $document->url : null];
            }
        }

        return [] === $documents ? null : ['text' => $this->trans('margin.table.gaps', ['count' => \count($documents)]), 'documents' => $documents];
    }

    /**
     * @return array<string, mixed>
     */
    private function item(MarginCellItem $item, bool $assignable = false): array
    {
        $revenue = MarginCellItem::REVENUE === $item->source;

        return [
            'documentId' => $item->documentId,
            'label' => $item->label,
            'text' => $item->text,
            'href' => $item->url,
            'badge' => $revenue ? $this->trans('margin.sheet.kind.'.$item->kind) : $this->trans('margin.sheet.source.'.$item->source),
            'amount' => $this->money->shown($item->amountCzk),
            'occurrenceOn' => $item->occurrenceOn,
            // Assigning is a dialog of the Purchasing integration: offered only where that module's route exists.
            'assign' => $assignable ? $this->route(self::ASSIGN_ROUTE, ['id' => $item->documentId]) : null,
        ];
    }

    /**
     * @param array<string, string> $parameters
     */
    private function route(string $name, array $parameters): ?string
    {
        try {
            return $this->urls->generate($name, $parameters);
        } catch (RouteNotFoundException|InvalidParameterException) {
            return null;
        }
    }

    /**
     * @param array<string, string|int> $parameters
     */
    private function trans(string $key, array $parameters = []): string
    {
        return $this->translator->trans($key, $parameters);
    }
}
