<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Invoicing\Integration\Ui\Column;

use Foresi\Invoicing\Application\View\InvoiceLineLists;
use Foresi\Invoicing\Infrastructure\Column\LineRow;
use Foresi\Shared\Domain\View\AttributeType;
use Foresi\Ui\Contract\Attribute;
use Foresi\Ui\Contract\DataSource;

/**
 * The columns of the lines of an issued document and of a recurring invoice, those their details
 * always showed: the item with what other modules add after it, the quantity, the price, the VAT
 * rate and the total.
 */
final readonly class LineColumns implements DataSource
{
    public const array LISTS = [InvoiceLineLists::INVOICE, InvoiceLineLists::RECURRING];

    public function attributes(string $list): iterable
    {
        if (!\in_array($list, self::LISTS, true)) {
            return [];
        }
        $label = static fn (string $key): string => 'invoice.line.'.$key;

        return [
            new Attribute('text', $label('text'), AttributeType::Text, static fn (LineRow $row): string => $row->text, defaultVisible: true, defaultPosition: 10, cell: static fn (LineRow $row): array|string => [] === $row->badges ? $row->text : ['text' => $row->text, 'flags' => $row->badges], locked: true, truncate: true),
            new Attribute('quantity', $label('quantity'), AttributeType::Number, static fn (LineRow $row): string => $row->quantity, defaultVisible: true, defaultPosition: 20, cell: static fn (LineRow $row): string => $row->quantity, phone: false),
            new Attribute('price', $label('price'), AttributeType::Money, static fn (LineRow $row): string => $row->price, defaultVisible: true, defaultPosition: 30, cell: static fn (LineRow $row): string => $row->price, phone: false),
            new Attribute('rate', $label('rate'), AttributeType::Number, static fn (LineRow $row): string => $row->rate, defaultVisible: true, defaultPosition: 40, cell: static fn (LineRow $row): string => $row->rate, phone: false),
            new Attribute('total', $label('total'), AttributeType::Money, static fn (LineRow $row): string => $row->total, defaultVisible: true, defaultPosition: 50, cell: static fn (LineRow $row): string => $row->total),
        ];
    }
}
