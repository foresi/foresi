<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Import\Integration\Ui\Column;

use Foresi\Import\Application\View\ImportLists;
use Foresi\Import\Infrastructure\Column\HistoryRow;
use Foresi\Shared\Domain\View\AttributeType;
use Foresi\Ui\Contract\Attribute;
use Foresi\Ui\Contract\DataSource;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * The columns of the imports, those the history always showed: the file, when and who started
 * it, the records, the mode, how many it made, changed and refused, and its state.
 */
final readonly class ImportColumns implements DataSource
{
    public const string LIST = ImportLists::KEY;

    public function __construct(private TranslatorInterface $translator)
    {
    }

    public function attributes(string $list): iterable
    {
        if (self::LIST !== $list) {
            return [];
        }
        $label = static fn (string $key): string => 'import.history.column.'.$key;
        $when = fn (HistoryRow $row): string => $row->import->createdAt()->format($this->translator->trans('format.datetime'));
        $counts = [
            'created' => static fn (HistoryRow $row): ?int => $row->ran($row->import->created()),
            'updated' => static fn (HistoryRow $row): ?int => $row->ran($row->import->updated() + $row->import->restored()),
            'failed' => static fn (HistoryRow $row): ?int => $row->ran($row->import->failed()),
        ];
        $number = fn (?int $count): string => null === $count ? '' : $this->translator->trans('import.number', ['value' => $count]);
        $attributes = [
            new Attribute('file', $label('file'), AttributeType::Text, static fn (HistoryRow $row): string => $row->import->originalName(), defaultVisible: true, defaultPosition: 10, cell: static fn (HistoryRow $row): string => $row->import->originalName(), locked: true),
            new Attribute('when', $label('when'), AttributeType::Text, $when, defaultVisible: true, defaultPosition: 20, cell: $when),
            new Attribute('who', $label('who'), AttributeType::Text, static fn (HistoryRow $row): string => $row->who, defaultVisible: true, defaultPosition: 30, cell: static fn (HistoryRow $row): string => $row->who),
            new Attribute('target', $label('target'), AttributeType::Text, static fn (HistoryRow $row): string => $row->target, defaultVisible: true, defaultPosition: 40, cell: static fn (HistoryRow $row): string => $row->target),
            new Attribute('mode', $label('mode'), AttributeType::Text, static fn (HistoryRow $row): string => $row->mode, defaultVisible: true, defaultPosition: 50, cell: static fn (HistoryRow $row): string => $row->mode),
        ];
        foreach ($counts as $key => $count) {
            $attributes[] = new Attribute($key, $label($key), AttributeType::Number, $count, defaultVisible: true, defaultPosition: 10 + 10 * \count($attributes), cell: static fn (HistoryRow $row): string => $number($count($row)));
        }

        return [...$attributes, new Attribute('state', $label('state'), AttributeType::Text, static fn (HistoryRow $row): string => $row->state['label'], defaultVisible: true, defaultPosition: 90, cell: static fn (HistoryRow $row): array => $row->state)];
    }
}
