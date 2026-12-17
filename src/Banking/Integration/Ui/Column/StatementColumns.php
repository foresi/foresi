<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Banking\Integration\Ui\Column;

use Foresi\Banking\Application\View\StatementLists;
use Foresi\Banking\Infrastructure\Column\StatementRow;
use Foresi\Banking\Infrastructure\Controller\BankText;
use Foresi\Shared\Domain\Money;
use Foresi\Shared\Domain\View\AttributeType;
use Foresi\Ui\Contract\Attribute;
use Foresi\Ui\Contract\DataSource;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * The columns of the bank statements, those their tab always showed: the number, the period,
 * the opening and closing balance, the entries and when the statement came.
 */
final readonly class StatementColumns implements DataSource
{
    public const string LIST = StatementLists::KEY;

    public function __construct(private BankText $text, private TranslatorInterface $translator)
    {
    }

    public function attributes(string $list): iterable
    {
        if (self::LIST !== $list) {
            return [];
        }
        $label = static fn (string $key): string => 'bank.statement.column.'.$key;
        $shown = fn (?string $text): string => $text ?? $this->translator->trans('bank.statement.none');
        $money = fn (?Money $money): string => $shown($money instanceof Money ? $this->text->amount($money) : null);
        $received = fn (StatementRow $row): string => $this->text->time($row->statement->receivedAt());

        return [
            new Attribute('number', $label('number'), AttributeType::Text, static fn (StatementRow $row): ?string => $row->number, defaultVisible: true, defaultPosition: 10, cell: static fn (StatementRow $row): string => $shown($row->number), locked: true),
            new Attribute('period', $label('period'), AttributeType::Text, $this->period(...), defaultVisible: true, defaultPosition: 20, cell: fn (StatementRow $row): string => $shown($this->period($row))),
            new Attribute('opening', $label('opening'), AttributeType::Money, static fn (StatementRow $row): ?Money => $row->statement->openingBalance(), defaultVisible: true, defaultPosition: 30, cell: static fn (StatementRow $row): string => $money($row->statement->openingBalance()), phone: false),
            new Attribute('closing', $label('closing'), AttributeType::Money, static fn (StatementRow $row): ?Money => $row->statement->closingBalance(), defaultVisible: true, defaultPosition: 40, cell: static fn (StatementRow $row): string => $money($row->statement->closingBalance())),
            new Attribute('entries', $label('entries'), AttributeType::Number, static fn (StatementRow $row): int => $row->statement->entryCount(), defaultVisible: true, defaultPosition: 50, cell: static fn (StatementRow $row): string => (string) $row->statement->entryCount(), phone: false),
            new Attribute('received', $label('received'), AttributeType::Text, $received, defaultVisible: true, defaultPosition: 60, cell: $received, phone: false),
        ];
    }

    private function period(StatementRow $row): ?string
    {
        $format = $this->translator->trans('format.date');
        $from = $row->statement->periodFrom()?->format($format);
        $to = $row->statement->periodTo()?->format($format);
        if (null === $from || null === $to) {
            return $from ?? $to;
        }

        return $from === $to ? $from : $from."\u{a0}\u{2013} ".$to;
    }
}
