<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Idoklad\Integration\Ui\Column;

use Foresi\Idoklad\Application\View\IdokladHistoryLists;
use Foresi\Idoklad\Infrastructure\Column\IdokladHistoryRow;
use Foresi\Shared\Domain\View\AttributeType;
use Foresi\Ui\Contract\Attribute;
use Foresi\Ui\Contract\DataSource;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * The columns of the history of the move, those it always showed: when, what, how many records
 * and requests, and the state.
 */
final readonly class IdokladHistoryColumns implements DataSource
{
    public const string LIST = IdokladHistoryLists::KEY;

    public function __construct(private TranslatorInterface $translator)
    {
    }

    public function attributes(string $list): iterable
    {
        if (self::LIST !== $list) {
            return [];
        }
        $label = static fn (string $key): string => 'idoklad.history.column.'.$key;
        $number = fn (?int $count): ?string => null === $count ? null : $this->translator->trans('import.number', ['value' => $count]);
        $when = fn (IdokladHistoryRow $row): string => $row->at->format($this->translator->trans('format.datetime'));
        $what = static fn (IdokladHistoryRow $row): string => $row->what;

        return [
            new Attribute('when', $label('when'), AttributeType::Text, $when, defaultVisible: true, defaultPosition: 10, cell: $when),
            new Attribute('what', $label('what'), AttributeType::Text, $what, defaultVisible: true, defaultPosition: 20, cell: $what, locked: true),
            new Attribute('records', $label('records'), AttributeType::Number, static fn (IdokladHistoryRow $row): int => $row->records, defaultVisible: true, defaultPosition: 30, cell: static fn (IdokladHistoryRow $row): ?string => $number($row->records)),
            new Attribute('requests', $label('requests'), AttributeType::Number, static fn (IdokladHistoryRow $row): ?int => $row->requests, defaultVisible: true, defaultPosition: 40, cell: static fn (IdokladHistoryRow $row): ?string => $number($row->requests)),
            new Attribute('state', $label('state'), AttributeType::Text, static fn (IdokladHistoryRow $row): string => $row->badge['label'], defaultVisible: true, defaultPosition: 50, cell: static fn (IdokladHistoryRow $row): array => $row->badge),
        ];
    }
}
