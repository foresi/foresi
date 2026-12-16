<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Idoklad\Integration\Ui\Column;

use Foresi\Idoklad\Application\View\IdokladPullLists;
use Foresi\Idoklad\Infrastructure\Column\IdokladPullRow;
use Foresi\Shared\Domain\View\AttributeType;
use Foresi\Ui\Contract\Attribute;
use Foresi\Ui\Contract\DataSource;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * The columns of the latest pull, those it always showed: the list and its records.
 */
final readonly class IdokladPullColumns implements DataSource
{
    public const string LIST = IdokladPullLists::KEY;

    public function __construct(private TranslatorInterface $translator)
    {
    }

    public function attributes(string $list): iterable
    {
        if (self::LIST !== $list) {
            return [];
        }
        $name = static fn (IdokladPullRow $row): string => $row->label;

        return [
            new Attribute('list', 'idoklad.pull.column.list', AttributeType::Text, $name, defaultVisible: true, defaultPosition: 10, cell: $name, locked: true),
            new Attribute('records', 'idoklad.pull.column.records', AttributeType::Number, static fn (IdokladPullRow $row): int => $row->records, defaultVisible: true, defaultPosition: 20, cell: fn (IdokladPullRow $row): string => $this->translator->trans('import.number', ['value' => $row->records])),
        ];
    }
}
