<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Meetings\Infrastructure\Column;

use Foresi\Meetings\Application\SeriesView;
use Foresi\Meetings\Application\View\SeriesLists;
use Foresi\Shared\Domain\View\AttributeType;
use Foresi\Ui\Contract\Attribute;
use Foresi\Ui\Contract\DataSource;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * The columns of the meeting series, those the page always showed: the name, who sees it, the
 * members, how many meetings and the last one. The name names the row.
 */
final readonly class SeriesColumns implements DataSource
{
    public const string LIST = SeriesLists::KEY;

    public function __construct(private TranslatorInterface $translator)
    {
    }

    public function attributes(string $list): iterable
    {
        if (self::LIST !== $list) {
            return [];
        }
        $label = static fn (string $key): string => 'meetings.series.column.'.$key;
        $visibility = fn (SeriesView $view): string => $this->translator->trans('meetings.series.visibility.'.$view->series->visibility()->value);
        $members = static fn (SeriesView $view): string => implode(', ', array_column($view->members, 'name'));

        return [
            new Attribute('name', $label('name'), AttributeType::Text, static fn (SeriesView $view): string => $view->series->name(), defaultVisible: true, defaultPosition: 10, cell: static fn (SeriesView $view): string => $view->series->name(), locked: true, truncate: true),
            new Attribute('visibility', $label('visibility'), AttributeType::Text, $visibility, defaultVisible: true, defaultPosition: 20, cell: $visibility, phone: false),
            new Attribute('members', $label('members'), AttributeType::Text, $members, defaultVisible: true, defaultPosition: 30, cell: $members, phone: false, truncate: true),
            new Attribute('meetings', $label('meetings'), AttributeType::Number, static fn (SeriesView $view): int => $view->meetings, defaultVisible: true, defaultPosition: 40, cell: static fn (SeriesView $view): array => ['text' => (string) $view->meetings, 'numeric' => true]),
            new Attribute('last', $label('last'), AttributeType::Date, static fn (SeriesView $view): ?\DateTimeImmutable => $view->lastHeldOn, defaultVisible: true, defaultPosition: 50, cell: fn (SeriesView $view): string => $view->lastHeldOn?->format($this->translator->trans('format.date')) ?? '', phone: false),
        ];
    }
}
