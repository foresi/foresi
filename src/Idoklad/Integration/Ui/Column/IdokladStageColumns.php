<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Idoklad\Integration\Ui\Column;

use Foresi\Idoklad\Application\View\IdokladStageLists;
use Foresi\Idoklad\Domain\ImportOutcome;
use Foresi\Idoklad\Infrastructure\Column\IdokladStageRow;
use Foresi\Shared\Domain\View\AttributeType;
use Foresi\Ui\Contract\Attribute;
use Foresi\Ui\Contract\DataSource;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * The columns of the sections of a report, those it always showed: the section and how many of its
 * records ended in each outcome.
 */
final readonly class IdokladStageColumns implements DataSource
{
    public const string LIST = IdokladStageLists::KEY;

    public function __construct(private TranslatorInterface $translator)
    {
    }

    public function attributes(string $list): iterable
    {
        if (self::LIST !== $list) {
            return [];
        }
        $name = static fn (IdokladStageRow $row): string => $row->label;
        $attributes = [new Attribute('stage', 'idoklad.report.column.stage', AttributeType::Text, $name, defaultVisible: true, defaultPosition: 0, cell: $name, locked: true)];
        foreach (ImportOutcome::cases() as $outcome) {
            $count = static fn (IdokladStageRow $row): int => $row->count($outcome->value);
            $attributes[] = new Attribute($outcome->value, 'idoklad.outcome.'.$outcome->value, AttributeType::Number, $count, defaultVisible: true, defaultPosition: 10 * \count($attributes), cell: fn (IdokladStageRow $row): string => $this->translator->trans('import.number', ['value' => $count($row)]));
        }

        return $attributes;
    }
}
