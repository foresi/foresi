<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Banking\Integration\Ui\Controller;

use Foresi\Banking\Application\StatementChain;
use Foresi\Banking\Application\StatementGap;
use Foresi\Banking\Application\View\StatementLists;
use Foresi\Banking\Contract\StatementGapKind;
use Foresi\Banking\Domain\ReceivedStatement;
use Foresi\Banking\Infrastructure\Column\StatementRow;
use Foresi\Banking\Infrastructure\Controller\BankText;
use Foresi\Shared\Domain\Money;
use Foresi\Ui\Contract\WorkingState;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * The rows of the Statements tab: a table per account and source, newest statement
 * first. A gap is
 * said under the statement after it, as Odoo says on a statement that its opening
 * balance does not follow on "…or an earlier statement is missing"; a statement
 * whose entries do not add up says so under its closing balance.
 */
final readonly class StatementRows
{
    public function __construct(private BankText $text, private TranslatorInterface $translator)
    {
    }

    /**
     * @param list<ReceivedStatement> $statements
     *
     * @return list<StatementRow> chain by chain, the newest first in each
     */
    public function records(array $statements): array
    {
        $gaps = [];
        foreach (StatementChain::gaps($statements) as $gap) {
            $gaps[$gap->statement->id()][] = $gap;
        }
        $records = [];
        foreach (StatementChain::chains($statements) as $index => $chain) {
            $account = $this->text->account($chain[0]->account()->label(), $chain[0]->account()->iban());
            foreach (array_reverse($chain) as $statement) {
                $records[] = new StatementRow($statement, $index, $account, $statement->sequence()?->label() ?? $statement->statementRef(), $gaps[$statement->id()] ?? []);
            }
        }

        return $records;
    }

    /**
     * A row of Ui:DataTable. A gap is said under the balance it is of, or under the number
     * while that column is hidden.
     *
     * @return array<string, mixed>
     */
    public function row(StatementRow $row, WorkingState $working): array
    {
        $cells = $working->display->cells($row);
        $alert = null;
        if ([] !== $row->gaps) {
            $column = StatementGapKind::Inner === $row->gaps[0]->kind ? 'closing' : 'opening';
            $alert = [
                'text' => implode(' ', array_map($this->gapText(...), $row->gaps)),
                'column' => isset($cells[$column]) ? $column : 'number',
                'href' => null,
                'action' => null,
            ];
        }

        return [
            'id' => $row->statement->id(),
            'label' => $row->number ?? $this->translator->trans('bank.statement.none'),
            'cells' => $cells,
            'alert' => $alert,
        ];
    }

    public function field(StatementRow $row, string $field): mixed
    {
        return match ($field) {
            StatementLists::NUMBER => $row->number,
            StatementLists::ACCOUNT => $row->account,
            StatementLists::SOURCE => $row->statement->sourceId(),
            StatementLists::PERIOD_END => $row->statement->periodTo(),
            StatementLists::GAP => [] !== $row->gaps,
            default => null,
        };
    }

    /**
     * The rows the list shows, a table per account and source that has one.
     *
     * @param list<StatementRow>         $records every statement, as records() gave them
     * @param list<array<string, mixed>> $rows    the rows of the list that ListTable kept
     *
     * @return list<array{title: string, source: string, rows: list<array<string, mixed>>}>
     */
    public function chains(array $records, array $rows): array
    {
        $shown = array_column($rows, null, 'id');
        $chains = [];
        foreach ($records as $record) {
            $row = $shown[$record->statement->id()] ?? null;
            if (null === $row) {
                continue;
            }
            $chains[$record->chain] ??= ['title' => $record->account, 'source' => $record->statement->sourceId(), 'rows' => []];
            $chains[$record->chain]['rows'][] = $row;
        }

        return array_values($chains);
    }

    private function gapText(StatementGap $gap): string
    {
        return match ($gap->kind) {
            StatementGapKind::Number => $this->translator->trans('bank.statement.gap.number', [
                'previous' => $gap->previous?->sequence()?->label() ?? '',
                'current' => $gap->statement->sequence()?->label() ?? '',
            ]),
            StatementGapKind::Balance => $this->translator->trans('bank.statement.gap.balance', [
                'actual' => $this->money($gap->actual) ?? '',
                'expected' => $this->money($gap->expected) ?? '',
                'difference' => !$gap->actual instanceof Money || !$gap->expected instanceof Money ? '' : $this->text->amount($this->abs($gap->actual->minus($gap->expected))),
            ]),
            StatementGapKind::Inner => $this->translator->trans('bank.statement.gap.inner', [
                'expected' => $this->money($gap->expected) ?? '',
                'actual' => $this->money($gap->actual) ?? '',
            ]),
        };
    }

    private function money(?Money $money): ?string
    {
        return $money instanceof Money ? $this->text->amount($money) : null;
    }

    private function abs(Money $money): Money
    {
        return Money::ofMinor(abs($money->minor()), $money->currency());
    }
}
