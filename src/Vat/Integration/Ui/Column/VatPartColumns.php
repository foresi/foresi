<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Vat\Integration\Ui\Column;

use Foresi\Shared\Domain\View\AttributeType;
use Foresi\Ui\Contract\Attribute;
use Foresi\Ui\Contract\DataSource;
use Foresi\Vat\Application\View\VatPartLists;
use Foresi\Vat\Infrastructure\Column\VatPartRow;

/**
 * The columns of the parts of a VAT period, those the sheet always showed: the part, locked, and its
 * output and input VAT, which a part not counted yet says instead.
 */
final readonly class VatPartColumns implements DataSource
{
    public const string LIST = VatPartLists::KEY;

    public function attributes(string $list): iterable
    {
        if (self::LIST !== $list) {
            return [];
        }
        $label = static fn (VatPartRow $row): string => $row->label;
        $amount = static fn (?string $amount, VatPartRow $row): string|array => $amount ?? ['empty' => $row->empty];

        return [
            new Attribute('part', 'vat.page.sheet.part_column', AttributeType::Text, $label, defaultVisible: true, defaultPosition: 10, cell: $label, locked: true),
            new Attribute('output', 'vat.page.column.output', AttributeType::Money, static fn (VatPartRow $row): ?string => $row->output, defaultVisible: true, defaultPosition: 20, cell: static fn (VatPartRow $row): string|array => $amount($row->output, $row)),
            new Attribute('input', 'vat.page.column.input', AttributeType::Money, static fn (VatPartRow $row): ?string => $row->input, defaultVisible: true, defaultPosition: 30, cell: static fn (VatPartRow $row): string|array => $amount($row->input, $row)),
        ];
    }
}
