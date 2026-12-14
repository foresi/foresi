<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Idoklad\Integration\Ui\Column;

use Foresi\Idoklad\Application\View\IdokladYearLists;
use Foresi\Idoklad\Infrastructure\Column\IdokladYearRow;
use Foresi\Invoicing\Application\DocumentFormat;
use Foresi\Shared\Domain\Money;
use Foresi\Shared\Domain\View\AttributeType;
use Foresi\Ui\Contract\Attribute;
use Foresi\Ui\Contract\DataSource;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * The columns of the documents by year of a report, those it always showed: the year, the documents
 * and their sum in iDoklad and in Foresi, the difference, red when there is one, and what explains it.
 */
final readonly class IdokladYearColumns implements DataSource
{
    public const string LIST = IdokladYearLists::KEY;

    public function __construct(private TranslatorInterface $translator, private DocumentFormat $format)
    {
    }

    public function attributes(string $list): iterable
    {
        if (self::LIST !== $list) {
            return [];
        }
        $label = static fn (string $key): string => 'idoklad.report.column.'.$key;
        $number = fn (int $count): string => $this->translator->trans('import.number', ['value' => $count]);
        $money = fn (IdokladYearRow $row, Money $amount): string => $this->format->money($amount, $row->language);
        $difference = static fn (IdokladYearRow $row): array|string => $row->differs() ? ['label' => $money($row, $row->difference()), 'tone' => 'red'] : $money($row, $row->difference());
        $year = static fn (IdokladYearRow $row): string => $row->year;

        return [
            new Attribute('year', $label('year'), AttributeType::Text, $year, defaultVisible: true, defaultPosition: 10, cell: $year, locked: true),
            new Attribute('idoklad', $label('idoklad'), AttributeType::Number, static fn (IdokladYearRow $row): int => $row->idoklad, defaultVisible: true, defaultPosition: 20, cell: static fn (IdokladYearRow $row): string => $number($row->idoklad)),
            new Attribute('idoklad_sum', $label('idokladSum'), AttributeType::Money, static fn (IdokladYearRow $row): Money => $row->idokladSum, defaultVisible: true, defaultPosition: 30, cell: static fn (IdokladYearRow $row): string => $money($row, $row->idokladSum)),
            new Attribute('foresi', $label('foresi'), AttributeType::Number, static fn (IdokladYearRow $row): int => $row->foresi, defaultVisible: true, defaultPosition: 40, cell: static fn (IdokladYearRow $row): string => $number($row->foresi)),
            new Attribute('foresi_sum', $label('foresiSum'), AttributeType::Money, static fn (IdokladYearRow $row): Money => $row->foresiSum, defaultVisible: true, defaultPosition: 50, cell: static fn (IdokladYearRow $row): string => $money($row, $row->foresiSum)),
            new Attribute('difference', $label('difference'), AttributeType::Money, static fn (IdokladYearRow $row): Money => $row->difference(), defaultVisible: true, defaultPosition: 60, cell: $difference),
            new Attribute('unexplained', $label('unexplained'), AttributeType::Number, static fn (IdokladYearRow $row): int => $row->unexplained, defaultVisible: true, defaultPosition: 70, cell: static fn (IdokladYearRow $row): string => $number($row->unexplained)),
            new Attribute('foreign', $label('foreign'), AttributeType::Number, static fn (IdokladYearRow $row): int => $row->foreign, defaultVisible: true, defaultPosition: 80, cell: static fn (IdokladYearRow $row): string => $number($row->foreign)),
        ];
    }
}
