<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Timesheet\Infrastructure\Column;

use Foresi\Shared\Domain\View\AttributeType;
use Foresi\Timesheet\Application\BudgetChangeRow;
use Foresi\Timesheet\Application\View\BudgetChangeLists;
use Foresi\Ui\Contract\Attribute;
use Foresi\Ui\Contract\DataSource;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * The columns of the changes of a project's time budget, those its Budget tab always showed:
 * the date, the hours, the note, the source and who entered it.
 */
final readonly class BudgetChangeColumns implements DataSource
{
    public const string LIST = BudgetChangeLists::KEY;

    public function __construct(private TranslatorInterface $translator)
    {
    }

    public function attributes(string $list): iterable
    {
        if (self::LIST !== $list) {
            return [];
        }
        $label = static fn (string $key): string => 'timesheet.budget.column.'.$key;
        $date = fn (BudgetChangeRow $row): string => $row->effectiveOn->format($this->translator->trans('format.date'));
        $hours = fn (BudgetChangeRow $row): string => $this->hours($row);
        $source = fn (BudgetChangeRow $row): string => null === $row->sourceActivityId ? '' : $this->translator->trans('timesheet.budget.source_activity');

        return [
            new Attribute('effective_on', $label('effective_on'), AttributeType::Date, static fn (BudgetChangeRow $row): \DateTimeImmutable => $row->effectiveOn, defaultVisible: true, defaultPosition: 10, cell: $date, locked: true),
            new Attribute('hours', $label('hours'), AttributeType::Number, $hours, defaultVisible: true, defaultPosition: 20, cell: static fn (BudgetChangeRow $row): array => ['text' => $hours($row), 'numeric' => true]),
            new Attribute('note', $label('note'), AttributeType::Text, static fn (BudgetChangeRow $row): string => $row->note, defaultVisible: true, defaultPosition: 30, cell: static fn (BudgetChangeRow $row): string => $row->note, truncate: true),
            new Attribute('source', $label('source'), AttributeType::Text, $source, defaultVisible: true, defaultPosition: 40, cell: $source, phone: false),
            new Attribute('author', $label('author'), AttributeType::Text, static fn (BudgetChangeRow $row): string => $row->authorName ?? '', defaultVisible: true, defaultPosition: 50, cell: static fn (BudgetChangeRow $row): string => $row->authorName ?? '', phone: false, truncate: true),
        ];
    }

    /**
     * The hours of a change with their sign, such as "+8 h".
     */
    public function hours(BudgetChangeRow $row): string
    {
        return $this->translator->trans('timesheet.budget.signed_hours', ['hours' => round($row->minutes / 60, 2)]);
    }
}
