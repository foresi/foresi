<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Timesheet\Integration\Ui\Column;

use Foresi\Shared\Application\Format\DurationText;
use Foresi\Shared\Domain\View\AttributeType;
use Foresi\Timesheet\Application\TimeGrouping;
use Foresi\Timesheet\Application\TimeTotal;
use Foresi\Timesheet\Application\View\TimeTotalLists;
use Foresi\Ui\Contract\Attribute;
use Foresi\Ui\Contract\DataSource;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * The columns of the totals of the time report, those it always showed: what they add up by, named
 * by it and locked, the project of a task, the entries, the billable time and the time; and for an
 * owner what is left to invoice (ADR 0057). The context is the grouping (GROUP) and, for an owner,
 * the money left to invoice by total (TO_INVOICE).
 */
final readonly class TimeTotalColumns implements DataSource
{
    public const string LIST = TimeTotalLists::KEY;
    /** What the totals add up by, a value of TimeGrouping, in the list's context. */
    public const string GROUP = 'group';
    /** In the list's context for an owner: what is left to invoice of each total, in words, by its key (ADR 0057). */
    public const string TO_INVOICE = 'to_invoice';

    public function __construct(private TranslatorInterface $translator, private DurationText $duration)
    {
    }

    /**
     * What a total is of, also the time of a project without a task.
     */
    public function name(TimeTotal $total): string
    {
        return $total->label ?? $this->translator->trans('timesheet.time.no_task');
    }

    public function attributes(string $list): iterable
    {
        if (self::LIST !== $list) {
            return [];
        }
        $attributes = [];
        foreach (TimeGrouping::cases() as $group) {
            $by = static fn (array $context): bool => $group->value === ($context[self::GROUP] ?? null);
            $attributes[] = new Attribute($group->value, 'timesheet.time.report.by.'.$group->value, AttributeType::Text, $this->name(...), defaultVisible: true, defaultPosition: 10, cell: $this->name(...), locked: true, truncate: true, available: $by);
        }
        $project = static fn (TimeTotal $total): ?string => $total->detail;
        $toInvoice = static function (TimeTotal $total, array $context = []): ?string {
            $texts = $context[self::TO_INVOICE] ?? [];

            return \is_array($texts) && \is_string($texts[$total->key] ?? null) ? $texts[$total->key] : null;
        };

        return [
            ...$attributes,
            new Attribute('task_project', 'work.task.field.project', AttributeType::Text, $project, defaultVisible: true, defaultPosition: 20, cell: $project, phone: false, truncate: true, available: static fn (array $context): bool => TimeGrouping::Task->value === ($context[self::GROUP] ?? null)),
            new Attribute('entries', 'timesheet.time.report.entries', AttributeType::Number, static fn (TimeTotal $total): int => $total->entries, defaultVisible: true, defaultPosition: 30, cell: static fn (TimeTotal $total): string => (string) $total->entries, phone: false),
            new Attribute('billable', 'timesheet.time.report.billable_total', AttributeType::Number, static fn (TimeTotal $total): int => $total->billableMinutes, defaultVisible: true, defaultPosition: 40, cell: fn (TimeTotal $total): string => $this->duration->shown($total->billableMinutes), phone: false),
            new Attribute('minutes', 'timesheet.time.report.column.time', AttributeType::Number, static fn (TimeTotal $total): int => $total->minutes, defaultVisible: true, defaultPosition: 50, cell: fn (TimeTotal $total): string => $this->duration->shown($total->minutes)),
            new Attribute('to_invoice', 'timesheet.time.report.to_invoice', AttributeType::Text, $toInvoice, defaultVisible: true, defaultPosition: 60, cell: $toInvoice, phone: false, available: static fn (array $context): bool => \is_array($context[self::TO_INVOICE] ?? null)),
        ];
    }
}
